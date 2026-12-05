<?php

namespace Tests\Feature\Payments;

use App\Models\Environment;
use App\Models\EnvironmentPaymentConfig;
use App\Models\PaymentGatewaySetting;
use App\Models\Transaction;
use App\Services\Payments\PaymentGatewayResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CentralizedSubscriptionTest extends TestCase
{
    use RefreshDatabase;

    private function setUpCentralized(): array
    {
        $provider = Environment::factory()->create(['is_active' => true, 'is_centralized_payment_provider' => true]);
        $tenant = Environment::factory()->create(['is_active' => true]);
        EnvironmentPaymentConfig::factory()->create([
            'environment_id' => $tenant->id,
            'use_centralized_gateways' => true,
            'is_active' => true,
        ]);
        $gateway = PaymentGatewaySetting::withoutGlobalScopes()->forceCreate([
            'environment_id' => $provider->id,
            'gateway_name' => 'TaraMoney',
            'code' => 'taramoney',
            'display_name' => 'TaraMoney',
            'status' => true,
            'is_default' => true,
            'mode' => 'live',
            'sort_order' => 0,
            'settings' => ['api_key' => 'k'],
        ]);

        return [$tenant, $gateway];
    }

    public function test_new_subscription_payments_refuse_a_shared_gateway(): void
    {
        [$tenant, $gateway] = $this->setUpCentralized();
        session(['current_environment_id' => $tenant->id]);

        $resolver = app(PaymentGatewayResolver::class);

        // subscribe / renew resolve by id from the request
        $this->assertNull($resolver->forId($gateway->id, $tenant->id));
        // continue-payment resolves from the stored order's tenant environment
        $this->assertNull($resolver->forCode('taramoney', $tenant->id));
    }

    public function test_a_refund_can_resolve_the_gateway_of_a_centralized_transaction(): void
    {
        [$tenant, $gateway] = $this->setUpCentralized();
        // An admin refund runs under the admin's own session, not the tenant's.
        session(['current_environment_id' => $tenant->id]);

        $this->assertNotNull(
            app(PaymentGatewayResolver::class)->forTransaction(new Transaction(['environment_id' => $tenant->id, 'payment_method' => 'taramoney', 'payment_gateway_setting_id' => $gateway->id])),
            'RefundService must resolve the gateway that took the payment'
        );
    }
}
