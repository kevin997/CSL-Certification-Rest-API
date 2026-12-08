<?php

declare(strict_types=1);

namespace App\Services\Learner;

/** Authenticates the first-party worker, never a learner or an instructor. */
final class CourseAccessServiceEnvelope
{
    private const VALIDITY = 30;
    private const OPS = ['availability', 'start', 'redeem', 'read'];

    /**
     * The nonce callback must atomically claim a nonce on a shared backend.
     * A missing/repeated nonce or outage fails closed. No public route yet.
     *
     * @param callable(string, int): bool $claimNonce
     */
    public function verify(
        string $key, string $method, string $path, string $host, string $operation, string $body,
        string $time, string $nonce, string $signature, int $now, callable $claimNonce,
    ): bool {
        if (strlen($key) < 32 || $method !== 'POST' || $path !== '/api/internal/temporary-course-access'
            || ! in_array($operation, self::OPS, true) || strlen($body) > 4096
            || strlen($host) > 253 || ! str_contains($host, '.') || $host !== strtolower($host) || str_ends_with($host, '.')
            || ! filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            || ! preg_match('/\A[1-9][0-9]{9}\z/D', $time)
            || ! preg_match('/\A[0-9a-f]{32}\z/D', $nonce)
            || ! preg_match('/\A[0-9a-f]{64}\z/D', $signature)
            || abs($now - (int) $time) > self::VALIDITY) {
            return false;
        }

        $expected = hash_hmac('sha256', implode("\n", [
            'kursa-temporary-course-access-v1', $method, $path, $host, $operation, $time, $nonce,
            hash('sha256', $body),
        ]), $key);

        if (! hash_equals($expected, $signature)) {
            return false;
        }

        try {
            return $claimNonce('temporary-course-access:'.hash('sha256', $nonce), (int) $time + self::VALIDITY - $now + 1);
        } catch (\Throwable) {
            return false;
        }
    }
}
