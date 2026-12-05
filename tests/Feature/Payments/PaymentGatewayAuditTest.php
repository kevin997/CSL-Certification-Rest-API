<?php

namespace Tests\Feature\Payments;

use App\Models\AuditLog;
use App\Models\Environment;
use App\Models\PaymentGatewaySetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PaymentGatewayAuditTest extends TestCase
{
    use RefreshDatabase;

    public function test_gateway_update_records_operational_changes_without_credential_values(): void
    {
        $space = Environment::factory()->create();
        $gateway = PaymentGatewaySetting::withoutGlobalScopes()->create([
            'environment_id' => $space->id,
            'gateway_name' => 'Stripe',
            'code' => 'stripe',
            'status' => false,
            'mode' => 'live',
            'settings' => ['secret_key' => 'fixture-old-secret'],
        ]);

        $gateway->update([
            'settings' => ['secret_key' => 'fixture-new-secret'],
            'status' => true,
            'webhook_url' => 'https://example.test/hook?token=fixture-query-secret',
        ]);
        $gateway->update(['status' => false]);

        $logs = AuditLog::withoutGlobalScopes()->where('source', 'payment_gateway_setting')->where('action', 'updated')->orderBy('id')->get();
        $this->assertCount(2, $logs);
        $this->assertTrue($logs[0]->metadata['settings_changed']);
        $this->assertFalse($logs[1]->metadata['settings_changed']);
        $this->assertSame(['status'], array_keys($logs[0]->metadata['changes']));
        $this->assertSame(['status'], array_keys($logs[0]->metadata['previous']));
        foreach (['fixture-old-secret', 'fixture-new-secret', 'fixture-query-secret'] as $secret) {
            $this->assertStringNotContainsString($secret, $logs->toJson());
        }
    }
}
