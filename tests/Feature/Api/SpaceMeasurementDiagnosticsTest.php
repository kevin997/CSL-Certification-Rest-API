<?php

namespace Tests\Feature\Api;

use App\Models\Environment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SpaceMeasurementDiagnosticsTest extends TestCase
{
    use RefreshDatabase;

    private const PATH = '/api/measurement-destinations';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    public function test_diagnostics_use_provider_specific_non_live_paths_and_do_not_return_vendor_bodies(): void
    {
        $headers = $this->owner('measure.example.test');
        config(['measurement.google_ads_developer_token' => 'synthetic-developer-token']);
        Http::fake([
            'graph.facebook.com/*' => Http::response(['events_received' => 1, 'raw' => 'not-for-client']),
            'www.google-analytics.com/debug/mp/collect*' => Http::response(['validationMessages' => []]),
            'business-api.tiktok.com/*' => Http::response(['code' => 0]),
            'googleads.googleapis.com/*' => Http::response(['results' => [['conversionAction' => ['id' => '33333', 'status' => 'ENABLED', 'category' => 'PURCHASE']]]]),
            'api.linkedin.com/rest/conversions/44444' => Http::response(['id' => 44444, 'enabled' => true, 'conversionMethod' => 'CONVERSIONS_API', 'type' => 'PURCHASE']),
        ]);

        foreach ([
            ['meta', '11111', 'test_accepted', ['test_code' => 'TEST123']],
            ['ga4', 'G-ABCDEFGH', 'payload_valid', []],
            ['tiktok', 'C12345678', 'test_accepted', ['test_code' => 'TEST123']],
            ['google_ads', '1234567890:33333', 'rule_accessible', []],
            ['linkedin', '44444', 'rule_accessible', []],
        ] as [$type, $target, $status, $extra]) {
            $id = $this->draft($headers, $type, $target);
            $this->postJson(self::PATH.'/'.$id.'/diagnose', ['event' => 'Purchase'] + $extra, $headers)
                ->assertOk()->assertExactJsonStructure(['data' => ['result'], 'environment' => ['id', 'name', 'primary_domain', 'domain_verified_at', 'is_demo', 'source', 'detected_domain', 'header_domain']])->assertJsonPath('data.result', $status);
        }
        Http::assertSentCount(5);
        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/11111/events')
            && $request['test_event_code'] === 'TEST123'
            && $request['data'][0]['event_name'] === 'Purchase'
            && ! str_contains(json_encode($request->data()), 'test-secret'));
        Http::assertSent(fn (Request $request) => str_contains($request->url(), '/debug/mp/collect?')
            && $request['events'][0]['name'] === 'purchase'
            && str_starts_with($request['events'][0]['params']['transaction_id'], 'kursa-test-')
            && ! str_contains(json_encode($request->data()), '@'));
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/event/track/')
            && $request['event_source_id'] === 'C12345678' && $request['test_event_code'] === 'TEST123');
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/customers/1234567890/googleAds:search')
            && str_contains($request['query'], 'conversion_action.id = 33333')
            && $request->hasHeader('developer-token', 'synthetic-developer-token'));
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/conversions/44444') && $request->method() === 'GET');
    }

    public function test_missing_test_code_unconfigured_event_and_other_tenant_never_call_a_provider(): void
    {
        $a = $this->owner('measure.example.test');
        $id = $this->draft($a, 'meta', '11111');
        $this->postJson(self::PATH.'/'.$id.'/diagnose', ['event' => 'Purchase'], $a)->assertUnprocessable();
        $this->postJson(self::PATH.'/'.$id.'/diagnose', ['event' => 'Lead', 'test_code' => 'TEST123'], $a)->assertUnprocessable();
        $b = $this->owner('other.example.test');
        $this->postJson(self::PATH.'/'.$id.'/diagnose', ['event' => 'Purchase', 'test_code' => 'TEST123'], $b)->assertNotFound();
        Http::assertNothingSent();
    }

    private function owner(string $host): array
    {
        $space = Environment::factory()->create(['primary_domain' => $host, 'domain_verified_at' => now()]);
        Sanctum::actingAs(User::findOrFail($space->owner_id));

        return ['X-Frontend-Domain' => $host];
    }

    private function draft(array $headers, string $type, string $target): int
    {
        return (int) $this->postJson(self::PATH, [
            'provider' => $type, 'destination_id' => $target, 'name' => 'Synthetic test',
            'events' => ['Purchase'], 'access_token' => 'test-secret-unused-credential',
        ], $headers)->assertCreated()->json('data.id');
    }
}
