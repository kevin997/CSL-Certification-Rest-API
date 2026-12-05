<?php

namespace App\Services\TeachingChannels;

/** Only call with the active teaching connection resolved by the server, over HTTPS.
 * Set a unique random secret per bot. Never consult a platform/admin secret.
 * A result proves an incoming message, not consent or a completed account link.
 */
final class TelegramWebhookProof
{
    public static function verify(int $tenant, int $connection, string $secret, ?string $header, string $raw): ?array
    {
        if ($tenant < 1 || $connection < 1 || !preg_match('/^[A-Za-z0-9_-]{32,256}$/D', $secret)
            || $header === null || !hash_equals($secret, $header) || strlen($raw) > 65536) {
            return null;
        }
        $data = json_decode($raw, true, 32, JSON_BIGINT_AS_STRING);
        $m = $data['message'] ?? null;
        if (!is_array($m) || !is_int($data['update_id'] ?? null) || $data['update_id'] < 0
            || ($m['chat']['type'] ?? null) !== 'private' || ($m['from']['is_bot'] ?? null) !== false
            || !is_int($m['from']['id'] ?? null) || $m['from']['id'] < 1 || ($m['chat']['id'] ?? null) !== $m['from']['id']
            || array_filter(array_keys($m), static fn ($k) => str_starts_with((string)$k, 'forward_'))
            || isset($m['via_bot']) || !is_string($m['text'] ?? null)
            || !preg_match('~^/start ([A-Za-z0-9_-]{43})$~D', $m['text'], $claim)) {
            return null;
        }
        return ['tenant'=>$tenant, 'connection'=>$connection, 'event_id'=>(string)$data['update_id'],
            'peer'=>(string)$m['from']['id'], 'claim'=>$claim[1]];
    }
}
