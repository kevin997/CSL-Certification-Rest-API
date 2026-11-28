<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class MetaBrowserEventTest extends TestCase
{
    private const ORIGIN = 'https://bootcamps.csl-brands.com';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware();
        config()->set('services.meta_conversions', [
            'pixel_id' => '123456',
            'access_token' => 'test-token',
            'api_version' => 'v23.0',
        ]);
        Http::preventStrayRequests();
        Http::fake(['graph.facebook.com/*' => Http::response(['events_received' => 1])]);
    }

    public function test_browser_config_is_uncached_and_only_returns_matching_origin_pixels(): void
    {
        $this->getJson('/api/meta/browser-config', ['Origin' => self::ORIGIN])->assertOk()
            ->assertJsonPath('pixel_ids', ['123456'])->assertHeader('Cache-Control', 'no-store, private');
        $this->getJson('/api/meta/browser-config', ['Origin' => 'https://elsewhere.csl-brands.com'])->assertOk()
            ->assertJsonPath('pixel_ids', []);
        Http::assertNothingSent();
    }

    public function test_consented_checkout_is_relayed_with_same_id_and_no_url_query(): void
    {
        $this->postJson('/api/meta/browser-events', $this->event('InitiateCheckout', [
            'event_id' => 'InitiateCheckout:order:42',
            'event_source_url' => self::ORIGIN.'/checkout/continue-payment/42?checkout_token=secret#token',
            'value' => 5000,
            'currency' => 'XAF',
        ]), ['Origin' => self::ORIGIN])->assertAccepted();

        Http::assertSent(fn ($request) => $request['data'][0]['event_id'] === 'InitiateCheckout:order:42'
            && $request['data'][0]['event_source_url'] === self::ORIGIN.'/checkout/continue-payment/42');
    }

    public function test_browser_cannot_claim_purchase_or_registration_and_must_consent_on_a_trusted_origin(): void
    {
        foreach (['Purchase', 'CompleteRegistration', 'Lead'] as $unsupported) {
            $this->postJson('/api/meta/browser-events', $this->event($unsupported), ['Origin' => self::ORIGIN])
                ->assertUnprocessable();
        }
        $this->postJson('/api/meta/browser-events', $this->event('ViewContent'), ['Origin' => 'https://elsewhere.csl-brands.com'])
            ->assertForbidden();
        $this->postJson('/api/meta/browser-events', $this->event('ViewContent', ['ads_measurement_consent' => false]), ['Origin' => self::ORIGIN])
            ->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_long_click_ids_are_accepted_and_malformed_ids_are_never_relayed(): void
    {
        $longFbc = 'fb.1.1700000000000.'.str_repeat('A', 300);
        $this->postJson('/api/meta/browser-events', $this->event('ViewContent', [
            'fbc' => $longFbc,
            'fbp' => ['false identifier'],
        ]), ['Origin' => self::ORIGIN])->assertAccepted();

        Http::assertSent(fn ($request) => $request['data'][0]['user_data']['fbc'] === $longFbc
            && ! array_key_exists('fbp', $request['data'][0]['user_data']));
    }

    public function test_rejected_events_do_not_log_payloads_or_contact_fields(): void
    {
        Log::spy();
        $this->postJson('/api/meta/browser-events', $this->event('ViewContent', [
            'event_source_url' => 'not-a-url',
            'fbp' => 'fb.1.1700000000000.1234567890',
            'fbc' => 'fb.1.1700000000000.9876543210',
            'email' => 'someone@example.test',
        ]), ['Origin' => self::ORIGIN])->assertUnprocessable();

        Log::shouldHaveReceived('warning')->with('Rejected meta browser event validation')->once();
        Http::assertNothingSent();
    }

    public function test_a_non_https_or_wrong_tenant_event_source_cannot_be_relayed(): void
    {
        foreach (['http://bootcamps.csl-brands.com/landing', 'https://elsewhere.csl-brands.com/landing'] as $url) {
            $this->postJson('/api/meta/browser-events', $this->event('ViewContent', ['event_source_url' => $url]),
                ['Origin' => self::ORIGIN])->assertUnprocessable();
        }
        Http::assertNothingSent();
    }

    private function event(string $name, array $overrides = []): array
    {
        return array_replace([
            'event_name' => $name,
            'event_id' => $name.':synthetic-id',
            'event_source_url' => self::ORIGIN.'/forms/facebook-tiktok-google-meta',
            'ads_measurement_consent' => true,
        ], $overrides);
    }
}
