<?php

namespace Tests\Feature;

use App\Models\DomainAttachmentRequest;
use App\Models\Environment;
use App\Models\EnvironmentUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class InstructorDomainAttachmentsTest extends TestCase
{
    use RefreshDatabase;

    private function setupSpace(): array
    {
        Http::preventStrayRequests();
        $owner = User::factory()->create(['role' => 'company_teacher']);
        $space = Environment::factory()->create(['owner_id' => $owner->id, 'primary_domain' => 'academy.example.test']);
        $this->actingAs($owner)->withSession(['current_environment_id' => $space->id]);

        return [$space, 'https://academy.example.test/api/instructor/domain-attachments'];
    }

    public function test_replay_is_idempotent_and_never_publishes_a_domain(): void
    {
        [$space, $url] = $this->setupSpace();
        $before = $space->getAllDomains();
        $payload = ['hostname' => 'MySpace.getkursa.space'];
        $expected = ['hostname' => 'myspace.getkursa.space', 'status' => 'pending', 'dns_records' => []];
        $this->postJson($url, $payload)->assertCreated()->assertJsonPath('data', $expected);
        $this->postJson($url, $payload)->assertOk()->assertJsonPath('data', $expected);
        $this->getJson($url)->assertOk()->assertJsonPath('data', [$expected]);
        $this->assertDatabaseCount('domain_attachment_requests', 1);
        $this->assertSame($before, $space->fresh()->getAllDomains());
    }

    public function test_owner_cannot_claim_foreign_hosts_or_view_foreign_requests(): void
    {
        [$space, $url] = $this->setupSpace();
        $other = Environment::factory()->create(['primary_domain' => 'other.example.org', 'additional_domains' => ['Classes.Example.Org'], 'is_active' => false]);
        DomainAttachmentRequest::create(['environment_id' => $other->id, 'hostname' => 'another.example.org']);
        foreach (['other.example.org', 'classes.example.org', 'another.example.org'] as $hostname) {
            $this->postJson($url, compact('hostname'))->assertConflict()->assertJsonMissingPath('data');
        }
        $this->getJson($url.'?environment_id='.$other->id)->assertOk()->assertJsonCount(0, 'data');
        $this->postJson($url, ['hostname' => 'ok.example.org', 'environment_id' => $other->id])->assertUnprocessable();
    }

    public function test_non_admin_staff_and_foreign_owner_cannot_write(): void
    {
        [$space, $url] = $this->setupSpace();
        foreach (['instructor', 'learner', 'admin'] as $role) {
            $user = User::factory()->create(['role' => 'learner']);
            EnvironmentUser::create(['environment_id' => $space->id, 'user_id' => $user->id, 'role' => $role]);
            $this->actingAs($user)->withSession(['current_environment_id' => $space->id]);
            $result = $this->postJson($url, ['hostname' => 'learn.school.org']);
            $role === 'admin' ? $result->assertCreated() : $result->assertForbidden();
        }
    }

    public function test_invalid_and_platform_names_rejected(): void
    {
        [$space, $url] = $this->setupSpace();
        foreach (['getkursa.space', 'admin.getkursa.space', 'a.b.getkursa.space', 'customer.vercel.app', 'console.olkoo.com', 'learning.csl-brands.com', 'https://x.org', '*.host.org', '127.0.0.1', 'x.local', 'x.org/try'] as $hostname) {
            $this->postJson($url, compact('hostname'))->assertUnprocessable();
        }
        $this->assertDatabaseCount('domain_attachment_requests', 0);
    }
    public function test_managed_onboarding_queues_once_and_does_not_queue_custom_or_demo(): void
    {
        [$space] = $this->setupSpace();
        $space->update(['primary_domain' => 'newspace.getkursa.space', 'is_active' => true, 'is_demo' => false]);
        DomainAttachmentRequest::queueManagedOnboarding($space, true);
        DomainAttachmentRequest::queueManagedOnboarding($space, true);
        $this->assertDatabaseHas('domain_attachment_requests', [
            'environment_id' => $space->id, 'hostname' => 'newspace.getkursa.space', 'status' => 'pending',
        ]);
        $this->assertDatabaseCount('domain_attachment_requests', 1);
        $space->update(['primary_domain' => 'custom.example.org']);
        DomainAttachmentRequest::queueManagedOnboarding($space, false);
        $space->update(['primary_domain' => 'demoexample.getkursa.space', 'is_demo' => true]);
        DomainAttachmentRequest::queueManagedOnboarding($space, true);
        $this->assertDatabaseCount('domain_attachment_requests', 1);
    }
}
