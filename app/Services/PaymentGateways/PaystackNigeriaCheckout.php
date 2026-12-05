<?php

namespace App\Services\PaymentGateways;

use App\Models\Order;
use App\Models\PaymentGatewaySetting;
use App\Models\Transaction;
use App\Services\Payments\WebhookProcessor;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

final class PaystackNigeriaCheckout
{
    /**
     * After the authenticated one-off order has been committed, reserve the provider reference
     * exactly once. A crash after claiming holds the order for reconciliation, never a new POST.
     */
    public function start(int $space, int $buyer, int $transactionId): array
    {
        abort_unless(config('paystack-checkout.sandbox'), 404);
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Paystack checkout must begin after the order commits.');
        }

        [$transaction, $client, $dispatch] = DB::transaction(function () use ($space, $buyer, $transactionId) {
            $transaction = Transaction::withoutGlobalScopes()->whereKey($transactionId)->where('environment_id', $space)
                ->where('customer_id', $buyer)->where('payment_method', 'paystack')->whereNull('deleted_at')->lockForUpdate()->first();
            abort_unless($transaction, 404);
            $order = Order::withoutGlobalScopes()->whereKey($transaction->order_id)->where('environment_id', $space)
                ->where('user_id', $buyer)->whereNull('deleted_at')->first();
            abort_unless($order && in_array($order->type, [Order::TYPE_STOREFRONT, Order::TYPE_SALES_FORM], true)
                && $transaction->purpose === Transaction::PURPOSE_COURSE_SALE, 404);
            $client = $this->client($transaction, $space);
            $this->assertExactNgN($transaction);
            abort_unless(filter_var($transaction->customer_email, FILTER_VALIDATE_EMAIL), 422);
            if ($transaction->gateway_transaction_id || $transaction->status !== Transaction::STATUS_PENDING
                || $order->status !== Order::STATUS_PENDING) {
                return [$transaction, $client, false];
            }

            $transaction->gateway_transaction_id = 'kursa-ng-'.Str::uuid();
            $transaction->saveOrFail();

            return [$transaction, $client, true];
        });

        if (! $dispatch) {
            return ['status' => $transaction->status === Transaction::STATUS_COMPLETED ? 'paid' : 'reconcile',
                'order_id' => $transaction->order_id];
        }

        try {
            $url = $client->initialize($transaction->gateway_transaction_id, (string) $transaction->expected_amount,
                (string) $transaction->customer_email);
        } catch (ConnectionException | \RuntimeException) {
            // There is no documented POST idempotency guarantee: a timeout is not a rejection.
            return ['status' => 'reconcile', 'order_id' => $transaction->order_id];
        }

        return ['status' => 'redirect', 'order_id' => $transaction->order_id, 'url' => $url];
    }

    /** The signed notification is only a trigger; settlement uses the authoritative verification API. */
    public function acceptSignedWebhook(int $space, string $raw, string $header): string
    {
        abort_unless(config('paystack-checkout.sandbox'), 404);
        abort_if(strlen($raw) > 65536, 413);
        $payload = json_decode($raw, true);
        $reference = $payload['data']['reference'] ?? null;
        abort_unless(is_string($reference) && preg_match('/^kursa-ng-[a-f0-9-]{36}$/D', $reference), 404);

        $transaction = Transaction::withoutGlobalScopes()->where('environment_id', $space)
            ->where('payment_method', 'paystack')->where('gateway_transaction_id', $reference)
            ->whereNull('deleted_at')->first();
        abort_unless($transaction && $transaction->purpose === Transaction::PURPOSE_COURSE_SALE, 404);
        $settings = $this->settings($transaction, $space);
        $secrets = $settings->getSetting('webhook_signing_secrets', []);
        abort_unless(is_array($secrets) && PaystackNigeriaClient::validSignature($raw, $header, $secrets, now()->timestamp), 401);
        if (($payload['event'] ?? null) !== 'charge.success') {
            return 'ignored';
        }
        if ($transaction->status === Transaction::STATUS_COMPLETED) {
            return 'duplicate';
        }
        $this->assertExactNgN($transaction);
        $client = $this->client($transaction, $space);
        if (! $client->succeeded($reference, (string) $transaction->expected_amount)) {
            return 'unverified';
        }

        return app(WebhookProcessor::class)->settle($transaction, 'completed', 'success', [
            'reference' => $reference, 'currency' => 'NGN', 'amount' => $transaction->expected_amount,
        ], null, [
            'gateway' => 'paystack', 'provider_event_id' => $reference, 'signature_valid' => true,
            'gateway_environment_id' => $space, 'event_type' => 'charge.success',
        ]);
    }

    private function client(Transaction $transaction, int $space): PaystackNigeriaClient
    {
        $settings = $this->settings($transaction, $space);

        try {
            return new PaystackNigeriaClient((string) $settings->getSetting('api_key'), 'sandbox');
        } catch (InvalidArgumentException) {
            abort(422, 'A valid Paystack sandbox credential is required.');
        }
    }

    private function settings(Transaction $transaction, int $space): PaymentGatewaySetting
    {
        abort_unless($transaction->payment_gateway_setting_id && (int) $transaction->environment_id === $space, 404);
        $settings = PaymentGatewaySetting::withoutGlobalScopes()->whereKey($transaction->payment_gateway_setting_id)
            ->where('environment_id', $space)->where('code', 'paystack')->where('mode', 'sandbox')->first();
        abort_unless($settings && $settings->status, 404);

        return $settings;
    }

    private function assertExactNgN(Transaction $transaction): void
    {
        abort_unless($transaction->currency === 'NGN' && $transaction->expected_currency === 'NGN', 422);

        try {
            $exact = PaystackNigeriaClient::kobo((string) $transaction->expected_amount)
                === PaystackNigeriaClient::kobo((string) $transaction->total_amount);
        } catch (InvalidArgumentException) {
            $exact = false;
        }
        abort_unless($exact, 422, 'Paystack amount does not match this order.');
    }
}
