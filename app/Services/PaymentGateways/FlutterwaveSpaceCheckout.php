<?php

namespace App\Services\PaymentGateways;

use App\Models\Environment;
use App\Models\Order;
use App\Models\PaymentGatewaySetting;
use App\Models\Transaction;
use App\Services\Commission\CommissionService;
use App\Services\Payments\WebhookProcessor;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class FlutterwaveSpaceCheckout
{
    public const CODE = 'flutterwave';

    public static function unsupportedCurrency(): \Illuminate\Http\JsonResponse
    {
        return response()->json([
            'success' => false,
            'code' => 'payment_gateway_currency_unsupported',
            'message' => 'This payment method requires native XAF pricing. A displayed currency estimate does not change the order currency.',
        ], 422);
    }

    public static function webhookUrl(int $environment): string
    {
        return rtrim(config('app.url'), '/').'/api/webhooks/flutterwave/'.$environment;
    }

    public static function xaf(mixed $value): int
    {
        abort_unless(is_scalar($value) && preg_match('/^([1-9][0-9]{0,9})(?:\.0+)?$/D', (string) $value, $m)
            && (int) $m[1] <= 2147483647, 422, 'A positive whole XAF amount is required.');

        return (int) $m[1];
    }

    public static function hasOpenAttempt(int $order): bool
    {
        return Transaction::withoutGlobalScopes()->where('order_id', $order)->where('payment_method', self::CODE)
            ->whereNull('deleted_at')->whereIn('status', ['pending', 'processing'])->exists();
    }

    public function start(int $space, int $orderId, ?int $requestedGateway = null): array
    {
        // A post before the caller commits could collect money for a rolled-back order.
        abort_if(DB::transactionLevel() !== 0, 409, 'Finish saving the order before opening checkout.');
        [$txn,$gateway,$send,$merchantEmail,$returnUrl] = DB::transaction(function () use ($space, $orderId, $requestedGateway) {
            $order = Order::withoutGlobalScopes()->where('environment_id', $space)->whereNull('deleted_at')->lockForUpdate()->findOrFail($orderId);
            abort_unless($order->status === Order::STATUS_PENDING && $order->payment_status !== 'paid' && in_array($order->type, [Order::TYPE_STOREFRONT, Order::TYPE_SALES_FORM], true), 409);
            $env = Environment::where('is_active', true)->whereNotNull('domain_verified_at')->findOrFail($space);
            abort_if($env->is_demo, 422);
            abort_unless(filter_var($env->primary_domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME), 422);
            $returnUrl = rtrim(config('app.url'), '/').'/api/payments/transactions/callback/success/'.$space;
            $gateway = PaymentGatewaySetting::withoutGlobalScopes()->where('environment_id', $space)->where('code', self::CODE)->where('mode', 'live')->where('status', true)
                ->when($requestedGateway, fn ($q) => $q->whereKey($requestedGateway))->firstOrFail();
            $this->client($gateway);
            abort_unless($order->currency === 'XAF' && filter_var($order->billing_email, FILTER_VALIDATE_EMAIL), 422, 'Flutterwave requires an XAF order and customer email.');
            $quote = app(CommissionService::class)->calculateTransactionAmountsWithCommissionIncluded($order->total_amount, $space, $order);
            $amount = self::xaf($order->total_amount);
            abort_unless(self::xaf($quote['total_amount']) === $amount, 422, 'Checkout total differs from order amount.');
            $txn = Transaction::withoutGlobalScopes()->where('order_id', $orderId)->whereNull('deleted_at')->whereIn('status', ['pending', 'processing', 'completed'])->lockForUpdate()->first();
            if ($txn) {
                abort_unless($txn->payment_method === self::CODE && (int) $txn->payment_gateway_setting_id === (int) $gateway->id
                    && (int) $txn->environment_id === $space && $txn->status === 'pending' && self::xaf($txn->expected_amount) === $amount, 409, 'Check the previous payment before opening another.');

                return [$txn, $gateway, false, $order->billing_email, $returnUrl];
            }
            $txn = Transaction::withoutGlobalScopes()->forceCreate([
                'transaction_id' => 'TXN_'.Str::uuid(), 'gateway_transaction_id' => 'kursa-flw-'.Str::uuid(), 'environment_id' => $space,
                'customer_id' => $order->user_id, 'customer_email' => $order->billing_email, 'order_id' => $orderId, 'payment_method' => self::CODE,
                'payment_gateway_setting_id' => $gateway->id, 'currency' => 'XAF', 'expected_currency' => 'XAF', 'amount' => $amount, 'expected_amount' => $amount, 'total_amount' => $amount,
                'fee_amount' => $quote['fee_amount'], 'tax_amount' => $quote['tax_amount'], 'tax_rate' => $quote['tax_rate'], 'tax_zone' => $quote['tax_zone'],
                'purpose' => Transaction::PURPOSE_COURSE_SALE, 'source_type' => 'order', 'source_id' => $orderId, 'status' => 'pending',
            ]);

            return [$txn, $gateway, true, $order->billing_email, $returnUrl];
        });

        $link = $txn->gateway_response['hosted_url'] ?? null;
        if ($send) {
            try {
                $link = $this->client($gateway)->initialize($txn->gateway_transaction_id, self::xaf($txn->expected_amount), $merchantEmail, $returnUrl.'?payment_ref='.rawurlencode($txn->transaction_id));
                // A very fast callback must not be overwritten by this late HTTP response.
                Transaction::withoutGlobalScopes()->whereKey($txn->id)->where('status', 'pending')->update(['gateway_response' => json_encode(['hosted_url' => $link], JSON_THROW_ON_ERROR)]);
            } catch (ConnectionException|\RuntimeException $e) {
                $link = null;
            }
        }
        if (! $link) {
            return ['success' => false, 'code' => 'payment_status_unverified', 'message' => 'Check the status of the existing payment. No second payment has been started.'];
        }

        return ['success' => true, 'transaction' => $txn, 'type' => 'payment_url', 'payment_type' => self::CODE, 'status' => 'pending', 'value' => $link, 'redirect_url' => $link];
    }

    public function webhook(int $space, string $body, string $signature): string
    {
        abort_if(strlen($body) > 65536, 413);
        $data = json_decode($body, true);
        $ref = $data['data']['tx_ref'] ?? '';
        abort_unless(is_string($ref) && preg_match('/^kursa-flw-[a-f0-9-]{36}$/D', $ref), 404);
        $txn = Transaction::withoutGlobalScopes()->where('environment_id', $space)->where('payment_method', self::CODE)->where('gateway_transaction_id', $ref)->whereNull('deleted_at')->firstOrFail();
        $gateway = PaymentGatewaySetting::withoutGlobalScopes()->where('environment_id', $space)->where('mode', 'live')->where('code', self::CODE)->findOrFail($txn->payment_gateway_setting_id);
        $secret = Crypt::decryptString($gateway->getSetting('webhook_secret'));
        abort_unless($secret !== '' && hash_equals($secret, $signature), 401);
        if (($data['event'] ?? null) !== 'charge.completed') {
            return 'ignored';
        }
        // v3 may deliver one failed notification per attempt on a still-reusable hosted link.
        // Acknowledge it without failing the whole order or opening a second charge.
        if (in_array($data['data']['status'] ?? null, ['failed', 'cancelled'], true)) {
            return 'ignored';
        }
        if ($txn->status === Transaction::STATUS_COMPLETED) {
            return 'duplicate';
        }
        $id = $data['data']['id'] ?? null;
        $amount = self::xaf($txn->expected_amount);
        if ((! is_int($id) && ! is_string($id)) || $txn->expected_currency !== 'XAF' || $txn->currency !== 'XAF'
            || self::xaf($txn->total_amount) !== $amount || ! $this->client($gateway)->verifiedPayment((string) $id, $ref, $amount)) {
            return 'unverified';
        }

        return app(WebhookProcessor::class)->settle($txn, 'completed', 'successful', ['amount' => $amount, 'currency' => 'XAF', 'reference' => $ref, 'provider_id' => (string) $id], null, [
            'gateway' => self::CODE, 'provider_event_id' => $ref, 'signature_valid' => true, 'gateway_environment_id' => $space, 'event_type' => 'charge.completed',
        ]);
    }

    /** Recover a missed webhook using only the original space, merchant setting and reference. */
    public function reconcile(Transaction $txn): string
    {
        $space = (int) $txn->environment_id;
        $ref = $txn->gateway_transaction_id;
        if ($txn->status !== 'pending' || $txn->payment_method !== self::CODE || $txn->purpose !== Transaction::PURPOSE_COURSE_SALE
            || $txn->currency !== 'XAF' || $txn->expected_currency !== 'XAF' || ! is_string($ref)
            || ! preg_match('/^kursa-flw-[a-f0-9-]{36}$/D', $ref)
            || ! Order::withoutGlobalScopes()->whereKey($txn->order_id)->where('environment_id', $space)->whereNull('deleted_at')->exists()) {
            return 'unverified';
        }
        $gateway = PaymentGatewaySetting::withoutGlobalScopes()->where('environment_id', $space)->where('mode', 'live')->where('code', self::CODE)->find($txn->payment_gateway_setting_id);
        $amount = self::xaf($txn->expected_amount);
        if (! $gateway || self::xaf($txn->total_amount) !== $amount) {
            return 'unverified';
        }
        $id = $this->client($gateway)->paidIdByReference($ref, $amount);
        if (! $id) {
            return 'unverified';
        }

        return app(WebhookProcessor::class)->settle($txn, 'completed', 'successful', ['amount' => $amount, 'currency' => 'XAF', 'reference' => $ref, 'provider_id' => $id], null, [
            'gateway' => self::CODE, 'provider_event_id' => $ref, 'signature_valid' => true, 'gateway_environment_id' => $space, 'event_type' => 's2s-verified',
        ]);
    }

    private function client(PaymentGatewaySetting $gateway): FlutterwaveCollectionClient
    {
        return new FlutterwaveCollectionClient(app(Factory::class), Crypt::decryptString($gateway->getSetting('secret_key')), 'live');
    }
}
