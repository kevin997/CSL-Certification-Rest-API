<?php

namespace Tests\Unit;

use App\Support\Tenancy\ManagedDnsPlan;
use PHPUnit\Framework\TestCase;

class ManagedDnsPlanTest extends TestCase
{
    public function test_assignment_ownership_and_dns_outcomes(): void
    {
        $host = 'demo-a.getkursa.space';
        $owner = [4 => [$host]];
        $target = 'abc.vercel-dns-017.com';
        $assignment = ['space_id' => 4, 'host' => $host, 'target' => $target];
        $set = ['name'=>'demo-a','type'=>'CNAME','records'=>[['content'=>$target.'.']]];
        $plan = fn ($zone) => ManagedDnsPlan::inspect($host, 4, $assignment, $owner, fn () => $zone);
        self::assertSame('already configured', $plan([$set]));
        self::assertStringStartsWith('ready for manual CNAME', $plan([array_merge($set,['name'=>'other'])]));
        self::assertStringStartsWith('conflict', $plan([array_merge($set,['type'=>'TXT'])]));
        self::assertStringStartsWith('conflict', $plan([$set,$set]));
        self::assertStringStartsWith('hold', $plan(null));
        $notRead = function () { self::fail('Unauthorized provider read'); };
        foreach (['www.getkursa.space','foo.example.com','getkursa.space','x.y.getkursa.space'] as $bad) {
            self::assertStringStartsWith('hold', ManagedDnsPlan::inspect($bad,4,$assignment,$owner,$notRead));
        }
        self::assertStringStartsWith('hold', ManagedDnsPlan::inspect($host,4,[],$owner,$notRead));
        self::assertStringStartsWith('hold', ManagedDnsPlan::inspect($host,5,$assignment,$owner,$notRead));
        self::assertStringStartsWith('hold', ManagedDnsPlan::inspect($host,4,$assignment,$owner+[8=>[$host]],$notRead));
    }
}
