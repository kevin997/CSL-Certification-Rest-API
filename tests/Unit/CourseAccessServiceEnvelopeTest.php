<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Learner\CourseAccessServiceEnvelope;
use PHPUnit\Framework\TestCase;

final class CourseAccessServiceEnvelopeTest extends TestCase
{
    public function test_accepts_only_authentic_narrow_fresh_request_once(): void
    {
        $e = new CourseAccessServiceEnvelope();
        $key = str_repeat('k', 32);
        $method = 'POST';
        $path = '/api/internal/temporary-course-access';
        $host = 'learn.example.test';
        $op = 'read';
        $body = '{"course":14}';
        $time = '1796752000';
        $nonce = str_repeat('a', 32);
        $sig = hash_hmac('sha256', implode("\n", ['kursa-temporary-course-access-v1', $method, $path, $host, $op, $time, $nonce, hash('sha256', $body)]), $key);
        $seen = [];
        $claim = static function (string $key, int $ttl) use (&$seen): bool {
            if (isset($seen[$key])) { return false; }
            $seen[$key] = $ttl;
            return true;
        };
        $this->assertFalse($e->verify($key, $method, $path, 'another.example.test', $op, $body, $time, $nonce, $sig, 1796752000, $claim));
        $this->assertFalse($e->verify($key, $method, $path, $host, 'redeem', $body, $time, $nonce, $sig, 1796752000, $claim));
        $this->assertFalse($e->verify($key, $method, $path, $host, $op, '{"course":15}', $time, $nonce, $sig, 1796752000, $claim));
        $this->assertFalse($e->verify($key, $method, $path, $host, $op, $body, $time, $nonce, $sig, 1796752031, $claim));
        $this->assertFalse($e->verify('', $method, $path, $host, $op, $body, $time, $nonce, $sig, 1796752000, $claim));
        $this->assertFalse($e->verify($key, $method, $path, $host, $op, $body, $time, $nonce, $sig, 1796752000, static fn () => throw new \RuntimeException()));
        $this->assertSame([], $seen);
        $this->assertTrue($e->verify($key, $method, $path, $host, $op, $body, $time, $nonce, $sig, 1796751970, $claim));
        $this->assertSame([61], array_values($seen));
        $this->assertFalse($e->verify($key, $method, $path, $host, $op, $body, $time, $nonce, $sig, 1796752030, $claim));
    }
}
