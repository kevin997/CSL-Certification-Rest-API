<?php

namespace Tests\Unit\Tenancy;

use App\Support\Tenancy\DomainClaimChallenge;
use App\Support\Tenancy\DomainClaimProofWriter;
use App\Support\Tenancy\DomainClaimVerification;
use App\Support\Tenancy\DomainOwnershipDns;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class DomainClaimVerificationTest extends TestCase
{
    private const HOST = 'classroom.example.net';

    public function test_exact_success_records_only_a_hash_with_a_post_dns_observation_time(): void
    {
        [$challenge, $dns, $store, $verifier, $after] = $this->fixture();
        $this->assertTrue($verifier->verify(7, 4, $challenge, 12, self::HOST));
        $this->assertSame([['_kursa-claim.'.self::HOST, 'kursa-claim='.$challenge->nonce]], $dns->lookups);
        $this->assertSame([[7,4,12,self::HOST,hash('sha256',$challenge->nonce),$challenge->expiresAt,$after]], $store->writes);
    }

    public function test_other_hostname_or_space_never_resolves_dns_or_writes(): void
    {
        [$challenge, $dns, $store, $verifier] = $this->fixture();
        $this->assertFalse($verifier->verify(7,4,$challenge,13,self::HOST));
        $this->assertFalse($verifier->verify(7,4,$challenge,12,'other.example.net'));
        $this->assertSame([], $dns->lookups);
        $this->assertSame([], $store->writes);
    }

    public function test_challenge_that_expires_during_dns_cannot_record_fresh_evidence(): void
    {
        [$challenge, $dns, $store, $verifier] = $this->fixture('2026-12-13T08:00:00+00:00');
        $this->assertFalse($verifier->verify(7,4,$challenge,12,self::HOST));
        $this->assertSame(1,count($dns->lookups));
        $this->assertSame([], $store->writes);
    }

    public function test_generation_rotated_during_dns_is_rejected_by_the_store(): void
    {
        [$challenge, $dns, $store, $verifier] = $this->fixture();
        $dns->onLookup=static function () use ($store): void { $store->generation=5; };
        $this->assertFalse($verifier->verify(7,4,$challenge,12,self::HOST));
        $this->assertSame([], $store->writes);
    }

    public function test_no_match_or_backward_clock_does_not_persist_evidence(): void
    {
        [$challenge, $dns, $store, $verifier] = $this->fixture();
        $dns->matched=false;
        $this->assertFalse($verifier->verify(7,4,$challenge,12,self::HOST));
        $this->assertSame([], $store->writes);
        [$challenge, , $store, $verifier] = $this->fixture('2026-12-11T07:59:59+00:00');
        $this->assertFalse($verifier->verify(7,4,$challenge,12,self::HOST));
        $this->assertSame([], $store->writes);
    }

    private function fixture(string $after='2026-12-11T08:00:01+00:00'): array
    {
        $start=new DateTimeImmutable('2026-12-11T08:00:00+00:00');
        $after=new DateTimeImmutable($after);
        $times=[$start,$after];
        $challenge=DomainClaimChallenge::issue(12,self::HOST,$start);
        $dns=new class extends DomainOwnershipDns {
            public array $lookups=[];
            public bool $matched=true;
            public ?\Closure $onLookup=null;
            public function hasTxt(string $name,string $value):bool
            {
                $this->lookups[]=[$name,$value];
                if ($this->onLookup!==null) {
                    ($this->onLookup)();
                }
                return $this->matched;
            }
        };
        $store=new class implements DomainClaimProofWriter {
            public array $writes=[];
            public int $generation=4;
            public function recordIfCurrent(int $claimId,int $generation,int $environmentId,string $hostname,
                string $nonceHash,DateTimeImmutable $expiresAt,DateTimeImmutable $observedAt): bool
            {
                if ($generation!==$this->generation) {
                    return false;
                }
                $this->writes[]=func_get_args();
                return true;
            }
        };
        $clock=static function () use (&$times): DateTimeImmutable {
            return array_shift($times) ?? throw new RuntimeException('Unexpected clock read.');
        };
        return [$challenge,$dns,$store,new DomainClaimVerification($dns,$store,$clock),$after];
    }
}
