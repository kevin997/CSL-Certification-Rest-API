<?php

namespace Tests\Unit\Tenancy;

use App\Support\Tenancy\DomainClaimChallenge;
use App\Support\Tenancy\DomainOwnershipDns;
use DateTimeImmutable;
use InvalidArgumentException;
use Tests\TestCase;

final class DomainClaimChallengeTest extends TestCase
{
    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-06T08:00:00Z');
    }

    public function test_exact_txt_record_for_the_current_space_and_host_is_required(): void
    {
        $now = $this->now();
        $claim = DomainClaimChallenge::issue(7, 'learn.school.org', $now);
        $dns = $this->createMock(DomainOwnershipDns::class);
        $record = $claim->dnsRecord();
        $this->assertSame('_kursa-claim.learn.school.org', $record['name']);
        $dns->expects($this->once())->method('hasTxt')->with($record['name'], $record['value'])->willReturn(true);
        $this->assertFalse($claim->provedBy($dns, 8, 'learn.school.org', $now));
        $this->assertFalse($claim->provedBy($dns, 7, 'school.org', $now));
        $this->assertFalse($claim->provedBy($dns, 7, 'learn.school.org', $claim->expiresAt));
        $this->assertTrue($claim->provedBy($dns, 7, 'learn.school.org', $now));
    }

    public function test_new_claim_does_not_reuse_old_txt_content(): void
    {
        $now = $this->now();
        $old = DomainClaimChallenge::issue(7, 'learn.school.org', $now);
        $new = DomainClaimChallenge::issue(7, 'learn.school.org', $now);
        $this->assertNotSame($old->dnsRecord()['value'], $new->dnsRecord()['value']);
        $dns = $this->createMock(DomainOwnershipDns::class);
        $dns->expects($this->once())->method('hasTxt')->willReturnCallback(
            fn (string $host, string $value): bool => $host === $old->dnsRecord()['name'] && $value === $old->dnsRecord()['value'],
        );
        $this->assertFalse($new->provedBy($dns, 7, 'learn.school.org', $now));
    }

    public function test_platform_hostname_does_not_use_the_customer_txt_challenge(): void
    {
        $this->expectException(InvalidArgumentException::class);
        DomainClaimChallenge::issue(7, 'academy.getkursa.space', $this->now());
    }

    public function test_host_must_be_canonical(): void
    {
        $this->expectException(InvalidArgumentException::class);
        DomainClaimChallenge::issue(7, 'https://Learn.School.Org/path', $this->now());
    }
}
