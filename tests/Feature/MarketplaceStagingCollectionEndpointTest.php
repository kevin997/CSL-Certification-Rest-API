<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MarketplaceStagingCollectionEndpointTest extends TestCase
{
    use RefreshDatabase;

    public function test_endpoint_is_dark_by_default_and_rejects_missing_and_invalid_credentials(): void
    {
        Http::fake();
        $url = '/api/internal/marketplace/collection/readback';
        $request = ['attempt_id' => 'b03052ea-3d51-401f-8eca-6cb440417971'];
        $secret = str_repeat('s', 36);
        config(['payments.marketplace.transport_secret' => $secret]);
        $this->withToken($secret)->postJson($url, $request)->assertNotFound();
        config(['payments.marketplace.enable_staging_collection' => true]);
        $this->flushHeaders()->postJson($url, $request)->assertUnauthorized();
        $this->withToken(str_repeat('n', 36))->postJson($url, $request)->assertUnauthorized();
        $this->withToken($secret)->postJson($url, [...$request, 'amount_minor' => 650])->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function test_authorized_readback_is_no_store_and_never_infers_payment(): void
    {
        Http::fake();
        $secret = str_repeat('r', 36);
        config([
            'payments.marketplace.transport_secret' => $secret,
            'payments.marketplace.enable_staging_collection' => true,
        ]);
        // This attempt is UUIDv1, outside the checkout service contract;
        // the service must refuse before tenancy/database/provider lookup.
        $id = 'e26ac150-89df-11eb-8dcd-0242ac130003';
        $this->withToken($secret)->postJson('/api/internal/marketplace/collection/readback', ['attempt_id' => $id])
            ->assertOk()->assertExactJson(['status' => 'unavailable', 'attempt_id' => $id])
            ->assertHeader('Cache-Control', 'no-store, private');
        Http::assertNothingSent();
    }
}
