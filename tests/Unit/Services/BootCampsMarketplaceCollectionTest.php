<?php

namespace Tests\Unit\Services;

use App\Models\Environment;
use App\Models\EnvironmentPaymentConfig;
use App\Models\PaymentGatewaySetting;
use App\Services\Payments\BootCampsMarketplaceCollection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class BootCampsMarketplaceCollectionTest extends TestCase
{
    use RefreshDatabase;

    public function test_discovery_is_opt_in_and_limited_to_nonproduction(): void
    {
        $this->gateway($this->bootCamps());
        $boundary = app(BootCampsMarketplaceCollection::class);

        $this->assertNull($boundary->discover());
        config(['payments.marketplace.enable_staging_collection' => true]);
        app()->instance('env', 'production');

        $this->assertNull($boundary->discover());
    }

    public function test_discovery_uses_bootcamps_active_sandbox_config_without_exposing_credentials(): void
    {
        config(['payments.marketplace.enable_staging_collection' => true]);
        $gateway = $this->gateway($this->bootCamps());

        $this->assertSame(
            ['gateway_id' => $gateway->id, 'code' => 'taramoney', 'mode' => 'sandbox'],
            app(BootCampsMarketplaceCollection::class)->discover()
        );
    }

    public function test_foreign_and_unresolved_central_owners_are_denied(): void
    {
        config(['payments.marketplace.enable_staging_collection' => true]);
        $bootCamps = $this->bootCamps();
        $this->gateway($bootCamps);
        $other = Environment::factory()->create();
        $this->gateway($other);
        EnvironmentPaymentConfig::factory()->create([
            'environment_id' => $bootCamps->id,
            'use_centralized_gateways' => true,
            'is_active' => true,
        ]);
        $boundary = app(BootCampsMarketplaceCollection::class);

        config(['payments.centralized.environment_id' => $other->id]);
        $this->assertNull($boundary->discover());
        config(['payments.centralized.environment_id' => null, 'payments.centralized.environment_domain' => '']);
        $this->assertNull($boundary->discover());
    }

    public function test_missing_disabled_live_deleted_or_incomplete_setup_is_denied(): void
    {
        config(['payments.marketplace.enable_staging_collection' => true]);
        $boundary = app(BootCampsMarketplaceCollection::class);
        $this->assertNull($boundary->discover());
        $bootCamps = $this->bootCamps();
        $this->assertNull($boundary->discover());
        $gateway = $this->gateway($bootCamps, ['status' => false]);
        $this->assertNull($boundary->discover());
        $gateway->update(['status' => true, 'mode' => 'live']);
        $this->assertNull($boundary->discover());
        $gateway->update(['mode' => 'sandbox', 'settings' => ['api_key' => 'fixture', 'test_mode' => true]]);
        $this->assertNull($boundary->discover());
        $gateway->update(['settings' => $this->sandboxSettings()]);
        $gateway->delete();
        $this->assertNull($boundary->discover());
    }

    public function test_server_verified_receipt_must_match_the_saved_attempt_exactly(): void
    {
        Http::preventStrayRequests();
        config(['payments.marketplace.enable_staging_collection' => true]);
        $saved = [
            'attempt_id' => 'fixture-attempt',
            'gateway_id' => 14,
            'merchant_id' => 'fixture-sandbox-merchant',
            'provider_reference' => 'fixture-session',
            'amount_minor' => 600,
            'currency' => 'XAF',
        ];
        $receipt = $saved + ['status' => 'captured'];
        $boundary = app(BootCampsMarketplaceCollection::class);

        $this->assertTrue($boundary->matchesCapturedReceipt($saved, $receipt));
        foreach ([
            'attempt_id' => 'other-attempt',
            'gateway_id' => '14',
            'merchant_id' => 'other-merchant',
            'provider_reference' => 'other-session',
            'amount_minor' => 601,
            'currency' => 'USD',
            'status' => 'pending',
        ] as $field => $value) {
            $this->assertFalse($boundary->matchesCapturedReceipt($saved, array_replace($receipt, [$field => $value])), $field);
        }
        $this->assertFalse($boundary->matchesCapturedReceipt($saved, []));
        $invalid = array_replace($saved, ['amount_minor' => 0]);
        $this->assertFalse($boundary->matchesCapturedReceipt($invalid, $invalid + ['status' => 'captured']));
        config(['payments.marketplace.enable_staging_collection' => false]);
        $this->assertFalse($boundary->matchesCapturedReceipt($saved, $receipt));
    }

    private function bootCamps(): Environment
    {
        return Environment::factory()->create(['id' => 15, 'primary_domain' => 'bootcamps.example.test']);
    }

    private function gateway(Environment $environment, array $overrides = []): PaymentGatewaySetting
    {
        return PaymentGatewaySetting::withoutGlobalScopes()->forceCreate(array_replace([
            'environment_id' => $environment->id,
            'gateway_name' => 'TaraMoney',
            'display_name' => 'TaraMoney',
            'code' => 'taramoney',
            'mode' => 'sandbox',
            'status' => true,
            'sort_order' => 0,
            'settings' => $this->sandboxSettings(),
        ], $overrides));
    }

    private function sandboxSettings(): array
    {
        return ['test_mode' => true, 'test_api_key' => 'fixture-key', 'test_business_id' => 'fixture-merchant'];
    }
}
