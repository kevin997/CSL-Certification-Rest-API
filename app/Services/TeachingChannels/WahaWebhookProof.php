<?php

namespace App\Services\TeachingChannels;

/** Supply only the server-resolved teaching connection and its unique HMAC key.
 * A matching code identifies a candidate peer only: require signed-in learner confirmation
 * and atomic claim consumption. Gateways may omit forwarding metadata.
 */
final class WahaWebhookProof
{
    public static function verify(int $tenant, int $connection, string $session, string $secret, ?string $algorithm, ?string $signature, string $raw): ?array
    {
        if ($tenant < 1 || $connection < 1 || $session === '' || strlen($secret) < 32 || strlen($raw) > 65536
            || $algorithm !== 'sha512' || $signature === null || !hash_equals(hash_hmac('sha512', $raw, $secret), $signature)) {
            return null;
        }
        $data = json_decode($raw, true, 32);
        $m = $data['payload'] ?? null;
        if (($data['event'] ?? null) !== 'message' || ($data['session'] ?? null) !== $session
            || !is_string($data['id'] ?? null) || !preg_match('/^evt_[A-Za-z0-9_-]{1,120}$/D', $data['id'])
            || !is_array($m) || ($m['fromMe'] ?? null) !== false || ($m['isForwarded'] ?? false) !== false
            || !is_string($m['from'] ?? null) || !preg_match('/^(?:[1-9][0-9]{5,14}@c\.us|[1-9][0-9]{0,19}@lid)$/D', $m['from'])
            || !is_string($m['body'] ?? null) || !preg_match('/^([A-Za-z0-9_-]{43})$/D', $m['body'], $claim)) {
            return null;
        }
        return ['tenant'=>$tenant,'connection'=>$connection,'event_id'=>$data['id'],'peer'=>$m['from'],'claim'=>$claim[1]];
    }
}
