<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Transaction;
use App\Payments\Olkoo\LiveQuote;
use App\Payments\Olkoo\LiveCheckout;
use App\Services\Payments\WebhookProcessor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use JsonException;
use Symfony\Component\HttpFoundation\Response;

final class OlkooPayLiveWebhookController extends Controller
{
    private const PREFIX = 'olkoo-pay:merchant-live-webhook:v1';

    public function __invoke(Request $request, WebhookProcessor $settlement): Response
    {
        if (config('olkoo-pay-live.webhook_enabled') !== true) {
            return $this->reply(404);
        }
        $linked = config('olkoo-pay-live.linked_spaces') === true;
        $secret = base64_decode((string) config($linked ? 'olkoo-pay-live.kursa_relay_key_base64'
            : 'olkoo-pay-live.webhook_secret_base64'), true);
        if (! is_string($secret) || strlen($secret) !== 32) {
            return $this->reply(404);
        }
        $raw = $request->getContent();
        if (! $request->isJson() || strlen($raw) > 16384) {
            return $this->reply(400);
        }
        $id = $this->header($request, 'Olkoo-Event-Id');
        $timestamp = $this->header($request, 'Olkoo-Event-Timestamp');
        $version = $this->header($request, 'Olkoo-Event-Key-Version');
        $signature = $this->header($request, $linked ? 'Olkoo-Relay-Signature' : 'Olkoo-Event-Signature');
        if (! $this->uuid($id) || ! is_string($timestamp) || ! preg_match('/^[0-9]{10}$/D', $timestamp)
            || abs(now()->timestamp - (int) $timestamp) > 300
            || ! is_string($version) || ! preg_match('/^[1-9][0-9]{0,17}$/D', $version)
            || (! $linked && $version !== (string) config('olkoo-pay-live.webhook_key_version'))
            || ! is_string($signature) || ! preg_match('/^[A-Za-z0-9_-]{43}$/D', $signature)) {
            return $this->reply(401);
        }
        $expected = rtrim(strtr(base64_encode(hash_hmac('sha256',
            ($linked ? 'olkoo-pay:kursa-live-relay:v1' : self::PREFIX)."\n".$timestamp."\n".$version."\n".$id."\n".$raw, $secret, true)), '+/', '-_'), '=');
        if (! hash_equals($expected, $signature)) {
            return $this->reply(401);
        }
        try {
            $event = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $this->reply(400);
        }

        if (! is_array($event) || ! is_string($event['tenantId'] ?? null)
            || ! preg_match('/^kursa:live:space:([1-9][0-9]{0,16})$/D', $event['tenantId'], $space)) {
            return $this->reply(422);
        }
        $environment = (int) $space[1];
        $binding = LiveCheckout::binding($environment);
        if ($binding === null) {
            return $this->reply(404);
        }
        $business = $binding['business'];
        $app = $binding['app'];
        if (($event['id'] ?? null) !== $id || ($event['schemaVersion'] ?? null) !== 1
            || ($event['environment'] ?? null) !== 'LIVE'
            || ($event['businessId'] ?? null) !== $business || ($event['applicationId'] ?? null) !== $app
            || ! $this->uuid($event['depositReference'] ?? null) || ! $this->uuid($event['consentReference'] ?? null)
            || ! is_string($event['orderId'] ?? null) || ! preg_match('/^[1-9][0-9]{0,16}$/D', $event['orderId'])
            || ! is_int($event['amountMinor'] ?? null) || $event['amountMinor'] <= 0 || ($event['currency'] ?? null) !== 'XAF'
            || ! in_array($event['type'] ?? null, ['payment.provider_confirmed', 'payment.provider_rejected'], true)) {
            return $this->reply(422);
        }
        $orderId = (int) $event['orderId'];
        $outcome = $event['type'] === 'payment.provider_confirmed' ? 'completed' : 'failed';
        $bodyHash = hash('sha256', $raw);

        return $this->reply(DB::transaction(function () use (
            $settlement, $event, $orderId, $environment, $business, $app, $outcome, $id, $bodyHash
        ): int {
            $order = Order::withoutGlobalScopes()->whereKey($orderId)->whereNull('deleted_at')
                ->where('environment_id', $environment)->where('payment_method', 'olkoo_pay')
                ->whereIn('type', [Order::TYPE_SALES_FORM, Order::TYPE_STOREFRONT])->lockForUpdate()->first();
            if ($order === null) {
                return 404;
            }
            $intent = DB::table('olkoo_pay_live_intents')->where([
                'order_id' => $orderId, 'environment_id' => $environment, 'business_id' => $business,
                'application_id' => $app, 'amount_minor' => $event['amountMinor'], 'currency' => 'XAF',
                'consent_reference' => $event['consentReference'],
            ])->lockForUpdate()->first();
            if ($intent === null) {
                return 404;
            }
            if ($intent->deposit_reference !== null && $intent->deposit_reference !== $event['depositReference']) {
                return 409;
            }
            $prior = DB::table('olkoo_pay_live_receipts')->where('order_id', $orderId)->first();
            if ($prior !== null) {
                return $prior->event_id === $id && hash_equals($prior->body_sha256, $bodyHash) ? 204 : 409;
            }
            if (DB::table('olkoo_pay_live_receipts')->where('event_id', $id)->exists()) {
                return 409;
            }
            $transaction = Transaction::withoutGlobalScopes()->whereKey($intent->transaction_id)->whereNull('deleted_at')
                ->where('order_id', $orderId)->where('environment_id', $environment)->where('merchant_environment_id', $environment)
                ->where('payment_method', 'olkoo_pay')->where('purpose', Transaction::PURPOSE_COURSE_SALE)
                ->lockForUpdate()->first();
            $source = $intent->source_currency;
            $sourceMinor = (int) $intent->source_amount_minor;
            if ($transaction === null || $order->currency !== $source
                || ($transaction->gateway_transaction_id !== null
                    && $transaction->gateway_transaction_id !== $event['depositReference'])
                || $transaction->expected_currency !== $source || $transaction->currency !== $source
                || LiveQuote::minor($order->getRawOriginal('total_amount'), $source) !== $sourceMinor
                || LiveQuote::minor($transaction->getRawOriginal('expected_amount'), $source) !== $sourceMinor
                || LiveQuote::minor($transaction->getRawOriginal('total_amount'), $source) !== $sourceMinor
                || LiveQuote::minor($transaction->getRawOriginal('converted_amount'), 'XAF') !== $event['amountMinor']
                || ! in_array($order->status, [Order::STATUS_PENDING, Order::STATUS_PROCESSING], true)
                || ! in_array($transaction->status, [Transaction::STATUS_PENDING, Transaction::STATUS_PROCESSING], true)) {
                return 409;
            }

            if ($intent->deposit_reference === null) {
                DB::table('olkoo_pay_live_intents')->where('order_id', $orderId)->update([
                    'deposit_reference' => $event['depositReference'], 'updated_at' => now(),
                ]);
            }
            if ($transaction->gateway_transaction_id === null) {
                $transaction->gateway_transaction_id = $event['depositReference'];
                $transaction->save();
            }
            // This confirms a course transaction only; no platform licence, refund or
            // merchant balance credit is represented by a provider payment notification.
            $result = $settlement->settle($transaction, $outcome, $outcome, [
                'type' => $event['type'], 'amount' => LiveQuote::majorString($sourceMinor, $source), 'currency' => $source,
                'provider_amount_xaf' => $event['amountMinor'],
                'deposit_reference' => $event['depositReference'],
            ], null, [
                'gateway' => 'olkoo_pay', 'provider_event_id' => $id, 'signature_valid' => true,
                'event_type' => $event['type'], 'gateway_environment_id' => $environment,
            ]);
            if ($result !== 'processed' && $result !== 'duplicate') {
                return 409;
            }
            DB::table('olkoo_pay_live_receipts')->insert([
                'event_id' => $id, 'order_id' => $orderId, 'body_sha256' => $bodyHash,
                'outcome' => $outcome, 'received_at' => now(),
            ]);

            return 204;
        }, 3));
    }

    private function uuid(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/D', $value) === 1;
    }

    private function header(Request $request, string $name): ?string
    {
        $values = $request->headers->all($name);

        return count($values) === 1 ? $values[0] : null;
    }

    private function reply(int $code): Response
    {
        return response('', $code, ['Cache-Control' => 'no-store']);
    }
}
