<?php

declare(strict_types=1);

namespace App\Services\PaymentGateways;

use App\Models\Environment;
use App\Models\Order;
use App\Models\PaymentGatewaySetting;
use App\Models\Transaction;
use App\Services\Commission\CommissionService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Works against an existing durable transaction. The checkout caller locks the order before creating it. */
final class CamPayHostedAttempt
{
    private function bound(int $space, int $transaction, bool $lock = false): array
    {
        $q = Transaction::withoutGlobalScopes()->whereNull('deleted_at')->where('environment_id', $space)
            ->where('payment_method', 'campay')->whereKey($transaction);
        $txn = ($lock ? $q->lockForUpdate() : $q)->firstOrFail();
        $order = Order::withoutGlobalScopes()->whereNull('deleted_at')->where('environment_id', $space)
            ->whereIn('type', [Order::TYPE_STOREFRONT, Order::TYPE_SALES_FORM])->findOrFail($txn->order_id);
        $gateway = PaymentGatewaySetting::withoutGlobalScopes()->whereNull('deleted_at')->where('environment_id', $space)
            ->where('mode', 'live')->where('code', 'campay')->findOrFail($txn->payment_gateway_setting_id);
        $amount = (string) $txn->expected_amount;
        abort_unless(preg_match('/\A([1-9][0-9]{0,8})(?:\.0+)?\z/', $amount, $m)
            && $txn->expected_currency === 'XAF' && $txn->currency === 'XAF' && $order->currency === 'XAF'
            && bccomp((string) $txn->total_amount, $amount, 2) === 0 && bccomp((string) $order->total_amount, $amount, 2) === 0, 422);

        return [$txn, $order, $gateway, (int) $m[1]];
    }

    private function client(PaymentGatewaySetting $gateway): CamPayCollectionClient
    {
        return new CamPayCollectionClient(app(Factory::class), Crypt::decryptString($gateway->getSetting('access_token')), 'live');
    }

    public function startOrder(int $space, int $orderId, ?int $gatewayId = null): array
    {
        abort_if(DB::transactionLevel() !== 0, 409);
        $id = DB::transaction(function () use ($space, $orderId, $gatewayId) {
            $order = Order::withoutGlobalScopes()->whereNull('deleted_at')->where('environment_id', $space)->lockForUpdate()->findOrFail($orderId);
            abort_unless(Environment::whereKey($space)->where('is_active', true)->whereNotNull('domain_verified_at')->exists()
                && $order->status === Order::STATUS_PENDING && $order->payment_status !== 'paid'
                && in_array($order->type, [Order::TYPE_STOREFRONT, Order::TYPE_SALES_FORM], true), 409);
            $gateway = PaymentGatewaySetting::withoutGlobalScopes()->whereNull('deleted_at')->where('environment_id', $space)
                ->where('code', 'campay')->where('mode', 'live')->where('status', true)->when($gatewayId !== null, fn ($q) => $q->whereKey($gatewayId))->firstOrFail();
            $quote = app(CommissionService::class)->calculateTransactionAmountsWithCommissionIncluded($order->total_amount, $space, $order);
            abort_unless($order->currency === 'XAF' && preg_match('/^[1-9][0-9]{0,8}(?:\\.0+)?$/D', (string) $order->total_amount)
                && bccomp((string) $quote['total_amount'], (string) $order->total_amount, 2) === 0, 422);
            $existing = Transaction::withoutGlobalScopes()->whereNull('deleted_at')->where('order_id', $order->id)
                ->whereIn('status', ['pending', 'processing', 'completed'])->lockForUpdate()->first();
            if ($existing) {
                abort_unless($existing->payment_method === 'campay' && (int) $existing->payment_gateway_setting_id === (int) $gateway->id, 409);

                return (int) $existing->id;
            }
            $txn = Transaction::withoutGlobalScopes()->forceCreate([
                'transaction_id' => 'TXN_'.Str::uuid(), 'environment_id' => $space, 'customer_id' => $order->user_id, 'customer_email' => $order->billing_email,
                'order_id' => $order->id, 'payment_method' => 'campay', 'payment_gateway_setting_id' => $gateway->id, 'currency' => 'XAF', 'expected_currency' => 'XAF',
                'amount' => $order->total_amount, 'expected_amount' => $order->total_amount, 'total_amount' => $order->total_amount, 'fee_amount' => $quote['fee_amount'],
                'tax_amount' => $quote['tax_amount'], 'tax_rate' => $quote['tax_rate'], 'tax_zone' => $quote['tax_zone'], 'purpose' => Transaction::PURPOSE_COURSE_SALE,
                'source_type' => 'order', 'source_id' => $order->id, 'status' => 'pending',
            ]);

            return (int) $txn->id;
        });

        return $this->start($space, $id);
    }

    public function start(int $space, int $transaction): array
    {
        abort_if(DB::transactionLevel() !== 0, 409);
        [$txn,$gateway,$amount,$dispatch,$url] = DB::transaction(function () use ($space, $transaction) {
            [$txn,$order,$gateway,$amount] = $this->bound($space, $transaction, true);
            abort_unless($gateway->status && $order->status === Order::STATUS_PENDING && $order->payment_status !== 'paid' && $txn->status === 'pending', 409);
            $this->client($gateway);
            $metadata = $txn->gateway_response ?: [];
            if (isset($metadata['campay_dispatch_claimed'])) {
                return [$txn, $gateway, $amount, false, $metadata['hosted_url'] ?? null];
            }
            $txn->gateway_response = array_merge($metadata, ['campay_dispatch_claimed' => true]);
            $txn->save();

            return [$txn, $gateway, $amount, true, null];
        });
        if ($dispatch) {
            $return = rtrim(config('app.url'), '/').'/api/payments/transactions/callback/success/'.$space.'?payment_ref='.rawurlencode($txn->transaction_id);
            try {
                $link = $this->client($gateway)->createHostedLink($txn->transaction_id, $amount, $return);
                DB::transaction(function () use ($space, $transaction, $link) {
                    [$row] = $this->bound($space, $transaction, true);
                    abort_unless($row->status === 'pending', 409);
                    $row->gateway_transaction_id = $link['reference'];
                    $row->gateway_response = array_merge($row->gateway_response, ['hosted_url' => $link['link']]);
                    $row->save();
                });
                $url = $link['link'];
            } catch (ConnectionException|\RuntimeException $e) {
                $url = null;
            }
        }

        return $url ? ['success' => true, 'transaction' => $txn->fresh(), 'status' => 'pending', 'type' => 'payment_url', 'payment_type' => 'campay', 'value' => $url, 'redirect_url' => $url]
            : ['success' => false, 'code' => 'payment_status_unverified', 'message' => 'Awaiting confirmation of the original payment attempt.'];
    }

    /** Caller authorizes status lookup and performs idempotent fulfillment only on true. */
    public function verified(int $space, int $transaction): bool
    {
        [$txn,,$gateway,$amount] = $this->bound($space, $transaction);
        if (! $txn->gateway_transaction_id || ! isset($txn->gateway_response['campay_dispatch_claimed'])) {
            return false;
        }

        return $this->client($gateway)->isPaid($txn->gateway_transaction_id,$txn->transaction_id,$amount);
    }
}
