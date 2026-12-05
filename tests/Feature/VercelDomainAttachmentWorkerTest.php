<?php

namespace Tests\Feature;

use App\Support\Tenancy\VercelDomainAttachment;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class VercelDomainAttachmentWorkerTest extends TestCase
{
    private string $host = 'www.school.com';
    private string $project = 'prj_test123';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['managed_dns.vercel_token' => str_repeat('x', 32), 'managed_dns.vercel_team_slug' => 'kursa-team',
            'managed_dns.vercel_project_id' => $this->project]);
    }

    private function domain(array $extra = []): array
    {
        return $extra + ['projectId' => $this->project, 'name' => $this->host, 'apexName' => 'school.com', 'verified' => true];
    }

    public function test_placeholder_neither_queries_storage_nor_calls_provider(): void
    {
        config(['managed_dns.vercel_token' => 'placeholder']);
        Http::fake();
        $this->artisan('domains:attach-vercel')->assertSuccessful();
        $this->assertSame(['pending', []], (new VercelDomainAttachment)->reconcile($this->host));
        Http::assertNothingSent();
    }

    public function test_add_scoped_domain_then_returns_exact_cname_and_txt(): void
    {
        Http::fakeSequence()->push([], 404)->push([], 200)->push($this->domain(['verified' => false, 'verification' => [
            ['type' => 'TXT', 'domain' => '_vercel.school.com', 'value' => 'vc-domain-verify=proof'],
            ['type' => 'TXT', 'domain' => '_vercel.other.com', 'value' => 'skip']]]))
            ->push(['misconfigured' => true, 'recommendedCNAME' => [['rank' => 1, 'value' => 'school.vercel-dns-002.com.']]]);
        [$status, $records] = (new VercelDomainAttachment)->reconcile($this->host);
        $this->assertSame('awaiting_verification', $status);
        $this->assertSame([
            ['type' => 'TXT', 'name' => '_vercel.school.com', 'value' => 'vc-domain-verify=proof'],
            ['type' => 'CNAME', 'name' => $this->host, 'value' => 'school.vercel-dns-002.com.'],
        ], $records);
        Http::assertSent(fn (Request $r) => $r->method() === 'POST'
            && $r->url() === "https://api.vercel.com/v10/projects/{$this->project}/domains?slug=kursa-team"
            && $r->data() === ['name' => $this->host]);
    }

    public function test_apex_uses_exact_ipv4_not_cname_and_waits_for_dns(): void
    {
        $this->host = 'school.com';
        Http::fakeSequence()->push($this->domain())->push(['misconfigured' => true, 'recommendedIPv4' => [
            ['rank' => 1, 'value' => ['76.76.21.21', '127.0.0.1']], ['rank' => 2, 'value' => ['8.8.8.8']]]]);
        $this->assertSame(['awaiting_dns', [['type' => 'A', 'name' => $this->host, 'value' => '76.76.21.21']]],
            (new VercelDomainAttachment)->reconcile($this->host));
        Http::assertSentCount(2);
    }

    public function test_conflict_does_not_force_assignment(): void
    {
        Http::fakeSequence()->push([], 404)->push([], 409)->push([], 404);
        $this->assertSame(['conflict', []], (new VercelDomainAttachment)->reconcile($this->host));
        Http::assertSentCount(3);
    }

    public function test_existing_foreign_or_preview_attachment_is_not_claimed(): void
    {
        Http::fakeSequence()->push($this->domain(['gitBranch' => 'dev']))->push($this->domain(['projectId' => 'prj_other']));
        foreach ([1,2] as $_) {
            $this->assertSame(['conflict', []], (new VercelDomainAttachment)->reconcile($this->host));
        }
        Http::assertSentCount(2);
    }

    public function test_already_added_project_domain_reconciles_without_another_write(): void
    {
        Http::fakeSequence()->push($this->domain())->push(['misconfigured' => false]);
        $this->assertSame(['attached', []], (new VercelDomainAttachment)->reconcile($this->host));
        Http::assertSentCount(2);
        Http::assertNotSent(fn (Request $r) => $r->method() !== 'GET');
    }
}
