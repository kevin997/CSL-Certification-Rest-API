<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\Learner\CourseAccessChallenge;
use PHPUnit\Framework\TestCase;

final class CourseAccessChallengeTest extends TestCase
{
    private const HOST = 'learn.example.test';
    private const OTHER = 'second.example.test';

    public function test_approval_is_bound_to_space_and_origin_and_cannot_be_replaced(): void
    {
        $start = CourseAccessChallenge::start(7, self::HOST, 1000);
        $pending = $start['challenge'];
        $this->assertNull($pending->approve(8, self::HOST, 11, 12, 13, 14, 1100));
        $this->assertNull($pending->approve(7, self::OTHER, 11, 12, 13, 14, 1100));
        $this->assertNull($pending->approve(7, self::HOST, 11, 12, 11, 14, 1100));
        $this->assertNull($pending->approve(7, self::HOST, 11, 12, 13, 14, 1600));
        $issued = $pending->approve(7, self::HOST, 11, 12, 13, 14, 1100);
        $this->assertNotNull($issued);
        $this->assertNull($issued['challenge']->approve(7, self::HOST, 11, 12, 13, 99, 1101));
        $this->assertNull($issued['challenge']->revoke()->approve(7, self::HOST, 11, 12, 13, 14, 1101));
        $this->assertSame(12, $issued['challenge']->enrollmentId);
        $this->assertSame(14, $issued['challenge']->courseId);
    }

    public function test_code_requires_requesting_browser_and_the_exact_space_and_host(): void
    {
        $start = CourseAccessChallenge::start(7, self::HOST, 1000);
        $other = CourseAccessChallenge::start(7, self::HOST, 1000);
        $issue = $start['challenge']->approve(7, self::HOST, 11, 12, 13, 14, 1100);
        $pending = $issue['challenge'];
        $code = $issue['approval_code'];
        $browser = $start['browser_secret'];
        $this->assertFalse($pending->canRead(7, self::HOST, 14, $browser, 1101));
        $this->assertNull($pending->redeem(7, self::HOST, $other['browser_secret'], $code, 1101));
        $this->assertNull($pending->redeem(8, self::HOST, $browser, $code, 1101));
        $this->assertNull($pending->redeem(7, self::OTHER, $browser, $code, 1101));
        $this->assertNull($pending->redeem(7, self::HOST, $browser, $code."\n", 1101));
        $this->assertNull($pending->redeem(7, self::HOST, $browser, str_repeat('A', 21), 1101));
        $this->assertNull($pending->redeem(7, self::HOST, $browser, $code, 1400));
        $this->assertNull($pending->revoke()->redeem(7, self::HOST, $browser, $code, 1399));
        $this->assertNotNull($pending->redeem(7, self::HOST, $browser, $code, 1399));
    }

    public function test_grant_rotates_browser_secret_then_rejects_replay_other_courses_and_expiry(): void
    {
        $start = CourseAccessChallenge::start(7, self::HOST, 1000);
        $issue = $start['challenge']->approve(7, self::HOST, 11, 12, 13, 14, 1550);
        $pending = $issue['challenge'];
        $code = $issue['approval_code'];
        $browser = $start['browser_secret'];
        $this->assertNull($pending->redeem(7, self::HOST, $browser, $code, 1600));
        $redeemed = $pending->redeem(7, self::HOST, $browser, $code, 1599);
        $grant = $redeemed['challenge'];
        $secret = $redeemed['grant_secret'];
        $this->assertNotSame($browser, $secret);
        $this->assertFalse($grant->canRead(7, self::HOST, 14, $browser, 1600));
        $this->assertTrue($grant->canRead(7, self::HOST, 14, $secret, 3398));
        $this->assertFalse($grant->canRead(7, self::HOST, 14, $secret, 3399));
        $this->assertFalse($grant->canRead(8, self::HOST, 14, $secret, 1600));
        $this->assertFalse($grant->canRead(7, self::OTHER, 14, $secret, 1600));
        $this->assertFalse($grant->canRead(7, self::HOST, 15, $secret, 1600));
        $this->assertFalse($grant->revoke()->canRead(7, self::HOST, 14, $secret, 1600));
        $this->assertNull($grant->redeem(7, self::HOST, $browser, $code, 1600));
        foreach ([$code, $secret, $browser] as $rawSecret) {
            $this->assertStringNotContainsString($rawSecret, serialize($pending));
            $this->assertStringNotContainsString($rawSecret, serialize($grant));
        }
    }

    public function test_rejects_noncanonical_origin(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        CourseAccessChallenge::start(7, 'https://learn.example.test/path', 1000);
    }
}
