<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use JsonException;
use Symfony\Component\HttpFoundation\Response;

final class OlkooPayTestWebhookController extends Controller
{
    private const PREFIX = 'olkoo-pay:merchant-webhook:v1';

    public function __invoke(Request $request): Response
    {
        $config = config('olkoo-pay-webhook');
        if (! is_array($config) || ($config['enabled'] ?? false) !== true) {
            return $this->reply(404);
        }

        $environment = filter_var($config['environment_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $business = $config['business_id'] ?? null;
        $application = $config['application_id'] ?? null;
        $version = filter_var($config['key_version'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $secret = base64_decode((string) ($config['secret_base64'] ?? ''), true);
        if ($environment === false || ! $this->isUuid($business) || ! $this->isUuid($application)
            || $version === false || ! is_string($secret) || strlen($secret) !== 32) {
            return $this->reply(404);
        }

        $raw = $request->getContent();
        if (! $request->isJson() || strlen($raw) > 16_384) {
            return $this->reply(400);
        }

        $eventId = $this->singleHeader($request, 'Olkoo-Event-Id');
        $timestamp = $this->singleHeader($request, 'Olkoo-Event-Timestamp');
        $receivedVersion = $this->singleHeader($request, 'Olkoo-Event-Key-Version');
        $signature = $this->singleHeader($request, 'Olkoo-Event-Signature');
        if (! $this->isUuid($eventId) || $timestamp === null || ! preg_match('/^[0-9]{10}$/D', $timestamp)
            || abs(now()->getTimestamp() - (int) $timestamp) > 300 || $receivedVersion !== (string) $version
            || $signature === null || ! preg_match('/^[A-Za-z0-9_-]{43}$/D', $signature)) {
            return $this->reply(401);
        }

        $wire = self::PREFIX."\n".$timestamp."\n".$receivedVersion."\n".$eventId."\n".$raw;
        $expected = rtrim(strtr(base64_encode(hash_hmac('sha256', $wire, $secret, true)), '+/', '-_'), '=');
        if (! hash_equals($expected, $signature)) {
            return $this->reply(401);
        }
        try {
            $event = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $this->reply(400);
        }
        if (! is_array($event) || ($event['id'] ?? null) !== $eventId || ($event['schemaVersion'] ?? null) !== 1
            || ($event['environment'] ?? null) !== 'TEST' || ($event['businessId'] ?? null) !== $business
            || ($event['applicationId'] ?? null) !== $application
            || ! in_array($event['type'] ?? null, ['payment.provider_confirmed', 'payment.provider_rejected'], true)
            || ! $this->isUuid($event['intentId'] ?? null) || ! is_string($event['orderId'] ?? null)
            || ! preg_match('/^[1-9][0-9]{0,17}$/D', $event['orderId'])
            || ! is_int($event['amountMinor'] ?? null) || $event['amountMinor'] <= 0 || ($event['currency'] ?? null) !== 'XAF') {
            return $this->reply(422);
        }

        $original = DB::table('olkoo_pay_test_intents')->where([
            'intent_id' => $event['intentId'],
            'environment_id' => $environment,
            'business_id' => $business,
            'application_id' => $application,
            'order_id' => $event['orderId'],
            'amount_minor' => $event['amountMinor'],
            'currency' => 'XAF',
        ])->first();
        if ($original === null) {
            return $this->reply(404);
        }
        $hash = hash('sha256', $raw);
        $receipt = DB::table('olkoo_pay_test_webhook_events')->where('intent_id', $original->intent_id)->first();
        if ($receipt !== null) {
            return $this->reply($receipt->event_id === $eventId && hash_equals($receipt->body_sha256, $hash) ? 204 : 409);
        }

        // Check the original space, not the effective/centralized gateway owner. A verified provider
        // notification is not settlement and does not change the order, enrollment or default rail.
        $validTestOrder = DB::table('orders')->where([
            'id' => $original->order_id, 'environment_id' => $environment,
            'payment_method' => 'olkoo_pay_test', 'currency' => 'XAF',
        ])->whereIn('type', ['storefront', 'sales_form'])->whereIn('status', ['pending', 'processing'])
            ->first(['total_amount']);
        if ($validTestOrder === null
            || ! preg_match('/^([1-9][0-9]{0,17})(?:\.0{1,2})?$/D', (string) $validTestOrder->total_amount, $current)
            || $current[1] !== (string) $event['amountMinor']) {
            return $this->reply(404);
        }

        DB::table('olkoo_pay_test_webhook_events')->insertOrIgnore([
            'event_id' => $eventId,
            'intent_id' => $original->intent_id,
            'event_type' => $event['type'],
            'body_sha256' => $hash,
            'received_at' => now(),
        ]);
        $saved = DB::table('olkoo_pay_test_webhook_events')->where('event_id', $eventId)->first();
        if ($saved !== null) {
            return $this->reply($saved->intent_id === $original->intent_id && hash_equals($saved->body_sha256, $hash) ? 204 : 409);
        }

        // Only acknowledge a committed row. A conflict on the intent's unique key can occur
        // if another terminal event won a concurrent insert.
        return $this->reply(DB::table('olkoo_pay_test_webhook_events')->where('intent_id', $original->intent_id)->exists() ? 409 : 503);
    }

    private function singleHeader(Request $request, string $header): ?string
    {
        $values = $request->headers->all($header);

        return count($values) === 1 ? $values[0] : null;
    }

    private function isUuid(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/D', $value) === 1;
    }

    private function reply(int $code): Response
    {
        return response('', $code, ['Cache-Control' => 'no-store']);
    }
}
