<?php

namespace Tests\Unit\Services;

use App\Services\Learner\SubscriptionCourseAccess as Access;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SubscriptionCourseAccessTest extends TestCase
{
    public static function cases(): iterable
    {
        $first = ['2026-12-01T10:00:00Z', '2027-01-01T10:00:00Z', true, 'active'];
        $renewal = ['2027-01-01T10:00:00Z', '2027-02-01T10:00:00Z', true, 'active'];

        yield 'before expiry' => [false, [$first], '2027-01-01T09:59:59Z', Access::ALLOWED];
        yield 'exactly at expiry' => [false, [$first], '2027-01-01T10:00:00Z', Access::RENEWAL_REQUIRED];
        yield 'pending renewal does not extend' => [false, [$first, array_replace($renewal, [2 => false])], '2027-01-01T10:00:00Z', Access::RENEWAL_REQUIRED];
        yield 'confirmed renewal unlocks' => [false, [$first, $renewal], '2027-01-01T10:00:00Z', Access::ALLOWED];
        yield 'independent valid purchase remains' => [true, [$first], '2027-02-01T10:00:00Z', Access::ALLOWED];
        yield 'period-end cancellation retains remaining paid time' => [false, [array_replace($first, [3 => 'cancel_pending'])], '2026-12-20T10:00:00Z', Access::ALLOWED];
        yield 'pause does not allow access' => [false, [array_replace($first, [3 => 'paused'])], '2026-12-20T10:00:00Z', Access::PAUSED];
        yield 'canceled immediately no longer allows access' => [false, [array_replace($first, [3 => 'canceled'])], '2026-12-20T10:00:00Z', Access::RENEWAL_REQUIRED];
        yield 'initial unpaid order grants nothing' => [false, [array_replace($first, [2 => false])], '2026-12-20T10:00:00Z', Access::NO_GRANT];
    }

    #[DataProvider('cases')]
    public function test_decisions(bool $independentGrant, array $periods, string $at, string $expected): void
    {
        $periods = array_map(static fn (array $p) => [
            'starts' => new DateTimeImmutable($p[0]), 'ends' => new DateTimeImmutable($p[1]), 'paid' => $p[2], 'status' => $p[3],
        ], $periods);
        self::assertSame($expected, (new Access)->decide($independentGrant, $periods, new DateTimeImmutable($at)));
    }
}
