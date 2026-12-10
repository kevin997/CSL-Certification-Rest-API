<?php

namespace Tests\Feature;

use App\Support\Tenancy\ManagedDnsPlan;
use App\Support\Tenancy\VercelDomainPreflight;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class VercelDomainPreflightTest extends TestCase
{
    public function test_read_only_requests_select_exact_project_and_ranked_cname(): void
    {
        $host = 'demo.getkursa.space';
        Http::preventStrayRequests();
        Http::fake([
            'api.vercel.com/v9/projects/prj_Kursa/domains/*' => Http::response(['name'=>$host, 'projectId'=>'prj_Kursa', 'verified'=>true]),
            'api.vercel.com/v6/domains/*' => Http::response(['recommendedCNAME'=>[
                ['rank'=>2, 'value'=>'other.vercel-dns.com'], ['rank'=>1,'value'=>'abc.vercel-dns-017.com.'],
            ]]),
        ]);
        $client = app(VercelDomainPreflight::class);
        $token = str_repeat('a',32);
        $assignment = fn () => $client->assignment($host, 4, $token, 'prj_Kursa', 'team-kursa');
        self::assertSame('ready for manual CNAME: demo -> abc.vercel-dns-017.com',
            ManagedDnsPlan::inspect($host, 4, $assignment, [4=>[$host]], fn () => []));
        Http::assertSentCount(2);
        Http::assertSent(fn ($request)=>$request->method()==='GET' && $request->hasHeader('Authorization','Bearer '.$token)
            && str_contains($request->url(), 'projectIdOrName=prj_Kursa') && str_contains($request->url(), 'slug=team-kursa'));
    }

    public function test_placeholder_and_unclaimed_host_do_not_make_requests(): void
    {
        Http::fake();
        $client = app(VercelDomainPreflight::class);
        self::assertSame([], $client->assignment('demo.getkursa.space', 4, 'placeholder', 'prj_Kursa', 'team-kursa'));
        self::assertStringStartsWith('hold', ManagedDnsPlan::inspect('demo.getkursa.space', 4, fn () => $client->assignment(
            'demo.getkursa.space', 4, str_repeat('b',32), 'prj_Kursa', 'team-kursa'), [9=>['demo.getkursa.space']], fn () => []));
        Http::assertNothingSent();
    }

    public function test_unverified_or_wrong_project_never_requests_cname(): void
    {
        Http::fake(['api.vercel.com/v9/projects/*'=>Http::response([
            'name'=>'demo.getkursa.space','projectId'=>'prj_Unrelated','verified'=>true,
        ])]);
        self::assertSame([], app(VercelDomainPreflight::class)->assignment('demo.getkursa.space', 4, str_repeat('c',32),'prj_Kursa','team-kursa'));
        Http::assertSentCount(1);
    }
}
