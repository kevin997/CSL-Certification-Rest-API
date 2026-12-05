<?php

declare(strict_types=1);

namespace App\Services\PaymentGateways;

/** CamPay's HS256 signature authenticates the webhook source, not the unbound request fields. */
final class CamPayWebhookSignature
{
    public static function valid(string $jwt, string $secret, int $now): bool
    {
        if ($secret === '' || strlen($jwt) > 4096 || ! preg_match('/\A([A-Za-z0-9_-]+)\.([A-Za-z0-9_-]+)\.([A-Za-z0-9_-]{43})\z/', $jwt, $m)) {
            return false;
        }
        $mac = rtrim(strtr(base64_encode(hash_hmac('sha256', $m[1].'.'.$m[2], $secret, true)), '+/', '-_'), '=');
        if (! hash_equals($mac, $m[3])) {
            return false;
        }
        $decode = static fn (string $s) => json_decode((string) base64_decode(strtr($s, '-_', '+/'), true), true);
        $header = $decode($m[1]);
        $claims = $decode($m[2]);

        return is_array($header) && ($header['alg'] ?? null) === 'HS256' && ! isset($header['crit']) &&
            is_array($claims) && ($claims['source'] ?? null) === 'campay' &&
            (! array_key_exists('exp', $claims) || (is_int($claims['exp']) && $claims['exp'] > $now)) &&
            (! array_key_exists('nbf', $claims) || (is_int($claims['nbf']) && $claims['nbf'] <= $now));
    }
}
