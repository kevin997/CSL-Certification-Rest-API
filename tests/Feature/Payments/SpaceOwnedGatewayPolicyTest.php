<?php

namespace Tests\Feature\Payments;

use App\Http\Controllers\Api\Admin\EnvironmentPaymentConfigController;
use App\Http\Controllers\Api\Instructor\PaymentConfigController;
use App\Http\Controllers\Api\Instructor\WithdrawalController;
use App\Models\Environment;
use App\Models\EnvironmentPaymentConfig;
use App\Models\Order;
use App\Models\PaymentGatewaySetting;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\User;
use App\Services\EnvironmentPaymentConfigService;
use App\Services\Payments\PaymentGatewayResolver;
use App\Services\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SpaceOwnedGatewayPolicyTest extends TestCase
{
    use RefreshDatabase;

    public function test_space_gateway_opt_in_and_withdrawal_mutations_are_retired(): void
    {
        $request = Request::create('/', 'POST');
        $this->assertSame(410, app(PaymentConfigController::class)->toggleCentralized($request)->getStatusCode());
        $this->assertSame(410, app(PaymentConfigController::class)->update($request)->getStatusCode());
        $this->assertSame(410, app(WithdrawalController::class)->store($request)->getStatusCode());
        $this->assertDatabaseCount('withdrawal_requests', 0);
        $this->assertDatabaseCount('environment_payment_configs', 0);
    }

    public function test_admin_cannot_enable_shared_gateways_for_a_space(): void
    {
        $admin = User::factory()->create(['role' => 'super_admin']);
        $space = Environment::factory()->create();
        $config = EnvironmentPaymentConfig::factory()->create(['environment_id' => $space->id, 'use_centralized_gateways' => false]);
        $request = Request::create('/', 'PUT', ['use_centralized_gateways' => true]);
        $request->setUserResolver(fn () => $admin);

        $this->assertSame(422, app(EnvironmentPaymentConfigController::class)->update($request, $space->id)->getStatusCode());
        $this->assertSame(410, app(EnvironmentPaymentConfigController::class)->toggle($request, $space->id)->getStatusCode());
        $this->assertFalse($config->fresh()->use_centralized_gateways);
        $this->assertFalse(app(EnvironmentPaymentConfigService::class)->enableCentralizedPayments($space->id));
    }

    public function test_service_updates_cannot_reenable_shared_gateways(): void
    {
        $space = Environment::factory()->create();
        EnvironmentPaymentConfig::factory()->create(['environment_id' => $space->id, 'use_centralized_gateways' => false]);
        $this->expectException(ValidationException::class);
        app(EnvironmentPaymentConfigService::class)->updateConfig($space->id, ['use_centralized_gateways' => true]);
    }

    public function test_current_space_configuration_reports_own_gateway_policy(): void
    {
        $response = app(PaymentConfigController::class)->getCentralizedConfig()->getData(true);
        $this->assertFalse($response['data']['use_centralized_gateways']);
        $this->assertFalse($response['data']['centralized_gateways_available']);
    }

    public function test_callbacks_use_recorded_gateway_after_a_space_connects_its_own_account(): void
    {
        $provider = Environment::factory()->create(['is_centralized_payment_provider' => true]);
        $space = Environment::factory()->create();
        EnvironmentPaymentConfig::factory()->create(['environment_id' => $space->id, 'use_centralized_gateways' => true, 'is_active' => true]);
        $oldGateway = $this->gateway($provider, false);
        $ownGateway = $this->gateway($space, true);
        $old = Transaction::withoutGlobalScopes()->create([
            'environment_id' => $space->id,
            'transaction_id' => 'legacy-product',
            'payment_method' => 'taramoney',
            'payment_gateway_setting_id' => $oldGateway->id,
            'amount' => 1000,
            'total_amount' => 1000,
            'currency' => 'XAF',
            'status' => 'pending',
        ]);
        $current = $old->replicate();
        $current->transaction_id = 'current-product';
        $current->payment_gateway_setting_id = $ownGateway->id;
        $current->save();
        $resolver = app(PaymentGatewayResolver::class);

        $this->assertSame($ownGateway->id, $resolver->forCode('taramoney', $space->id)?->id);
        $this->assertSame($oldGateway->id, $resolver->forWebhook('taramoney', $space->id, ['legacy-product'])?->id);
        $this->assertSame($ownGateway->id, $resolver->forWebhook('taramoney', $space->id, ['current-product'])?->id);
        $this->assertSame($oldGateway->id, $resolver->forTransaction($old)?->id);
        $this->assertTrue(EnvironmentPaymentConfig::where('environment_id', $space->id)->first()->use_centralized_gateways);
    }

    public function test_new_space_payments_cannot_fall_back_to_platform_credentials(): void
    {
        $space = Environment::factory()->create();
        PaymentGatewaySetting::withoutEvents(fn () => PaymentGatewaySetting::withoutGlobalScopes()->forceCreate([
            'environment_id' => null,
            'gateway_name' => 'TaraMoney',
            'code' => 'taramoney',
            'status' => true,
            'mode' => 'live',
            'settings' => ['api_key' => 'platform-key'],
        ]));

        $method = new \ReflectionMethod(PaymentService::class, 'getGatewaySettings');
        $this->assertNull($method->invoke(app(PaymentService::class), 'taramoney', $space->id));
    }

    public function test_signed_stripe_charge_with_database_metadata_uses_the_spaces_own_account(): void
    {
        [$space, $transaction] = $this->stripeTransaction();
        $object = [
            'id' => 'ch_own_account',
            'object' => 'charge',
            'status' => 'succeeded',
            'metadata' => ['transaction_id' => (string) $transaction->id],
        ];

        $this->stripeWebhook($space, 'charge.succeeded', $object, 'own-webhook-secret')
            ->assertOk()->assertJsonPath('message', 'Payment success processed');
        $this->assertSame('completed', $transaction->fresh()->status);
    }

    public function test_stripe_candidate_metadata_still_requires_the_selected_accounts_signature(): void
    {
        [$space, $transaction] = $this->stripeTransaction();
        $object = ['id' => 'ch_unsigned', 'metadata' => ['transaction_id' => (string) $transaction->id]];

        $this->stripeWebhook($space, 'charge.succeeded', $object, 'legacy-webhook-secret')->assertStatus(401);
        $this->assertSame('pending', $transaction->fresh()->status);
    }

    public function test_stripe_metadata_cannot_select_a_transaction_in_another_space(): void
    {
        [$space, $transaction] = $this->stripeTransaction();
        $otherSpace = Environment::factory()->create();
        $object = ['id' => 'ch_other_space', 'metadata' => ['transaction_id' => (string) $transaction->id]];

        $this->stripeWebhook($otherSpace, 'charge.succeeded', $object, 'own-webhook-secret')->assertStatus(404);
        $this->assertSame('pending', $transaction->fresh()->status);
    }

    public function test_stripe_refund_and_dispute_events_resolve_the_payment_intent_account(): void
    {
        foreach (['charge.refunded', 'refund.updated', 'charge.dispute.created'] as $type) {
            [$space, $transaction] = $this->stripeTransaction();
            $transaction->update(['status' => 'completed']);
            $object = [
                'id' => 'event-object-'.str_replace('.', '-', $type),
                'object' => $type === 'refund.updated' ? 'refund' : 'charge',
                'payment_intent' => $transaction->gateway_transaction_id,
                'charge' => 'ch_own_account',
                'status' => 'succeeded',
                'amount' => 1000,
                'amount_refunded' => 1000,
            ];

            $response = $this->stripeWebhook($space, $type, $object, 'own-webhook-secret')->assertOk();
            $this->assertNotSame('No matching transaction', $response->json('message'));
            if ($type === 'charge.dispute.created') {
                $this->assertSame('disputed', $transaction->fresh()->status);
            }
        }
    }

    #[DataProvider('ownGatewayCases')]
    public function test_paid_legacy_attempt_is_verified_with_its_recorded_account_before_local_gateway_checks(bool $hasOwnGateway): void
    {
        [$space, $order, $transaction, $legacy] = $this->taraAttempt($hasOwnGateway);
        Http::fake(['www.dklo.co/*' => Http::response([
            'status' => 'SUCCESS',
            'payload' => json_encode([
                'productId' => $transaction->transaction_id,
                'businessId' => 'legacy-business',
                'status' => 'SUCCESS',
                'amount' => 1000,
                'paymentId' => 'legacy-paid-'.$space->id,
            ]),
        ])]);

        $response = app(PaymentService::class)->processPayment($order->id, ['payment_method' => 'taramoney']);

        $this->assertTrue($response['success'], $response['message']);
        $this->assertTrue($response['already_paid']);
        $this->assertSame('completed', $transaction->fresh()->status);
        $this->assertSame($legacy->id, $transaction->fresh()->payment_gateway_setting_id);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/transactions/status') && $request['apiKey'] === 'legacy-key' && $request['businessId'] === 'legacy-business');
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/paymentlinks'));
    }

    public static function ownGatewayCases(): array
    {
        return ['without own gateway' => [false], 'with own gateway' => [true]];
    }

    public function test_unpaid_legacy_link_is_preserved_for_callbacks_and_a_fresh_own_account_attempt_is_created(): void
    {
        [$space, $order, $transaction, $legacy] = $this->taraAttempt(true);
        Http::fake([
            'www.dklo.co/api/tara/transactions/status' => Http::response([
                'status' => 'SUCCESS',
                'payload' => json_encode(['productId' => $transaction->transaction_id, 'businessId' => 'legacy-business', 'status' => 'PENDING']),
            ]),
            'www.dklo.co/api/tara/paymentlinks' => Http::response(['status' => 'SUCCESS', 'generalLink' => 'https://tara.example/new-own-account']),
        ]);

        $response = app(PaymentService::class)->processPayment($order->id, ['payment_method' => 'taramoney']);

        $this->assertTrue($response['success'], $response['message']);
        $this->assertNotSame($transaction->id, $response['transaction']->id);
        $this->assertSame($legacy->id, $transaction->fresh()->payment_gateway_setting_id);
        $this->assertSame('old-product-'.$space->id, $transaction->fresh()->transaction_id);
        $this->assertSame('pending', $transaction->fresh()->status);
        $this->assertStringNotContainsString('old-shared-account', json_encode($response));
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/paymentlinks') && $request['apiKey'] === 'own-key' && $request['businessId'] === 'own-business');
        $this->assertSame($space->id, $response['transaction']->environment_id);
    }

    public function test_unpaid_legacy_link_is_not_reused_without_a_space_owned_gateway(): void
    {
        [, $order, $transaction] = $this->taraAttempt(false);
        Http::fake(['www.dklo.co/*' => Http::response([
            'status' => 'SUCCESS',
            'payload' => json_encode(['productId' => $transaction->transaction_id, 'businessId' => 'legacy-business', 'status' => 'PENDING']),
        ])]);

        $response = app(PaymentService::class)->processPayment($order->id, ['payment_method' => 'taramoney']);

        $this->assertFalse($response['success']);
        $this->assertStringNotContainsString('old-shared-account', json_encode($response));
        $this->assertSame('old-product-'.$transaction->environment_id, $transaction->fresh()->transaction_id);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/paymentlinks'));
    }

    public function test_public_payment_creation_preserves_the_legacy_reference_and_adapter_response(): void
    {
        [$space, $order, $transaction, $legacy] = $this->taraAttempt(true);
        Http::fake([
            'www.dklo.co/api/tara/transactions/status' => Http::response([
                'status' => 'SUCCESS',
                'payload' => json_encode(['productId' => $transaction->transaction_id, 'businessId' => 'legacy-business', 'status' => 'PENDING']),
            ]),
            'www.dklo.co/api/tara/paymentlinks' => Http::response(['status' => 'SUCCESS', 'generalLink' => 'https://tara.example/new-own-account']),
        ]);

        $response = app(PaymentService::class)->createPayment((string) $order->id, 'taramoney');

        $this->assertTrue($response['success'], $response['message']);
        $this->assertSame('redirect_url', $response['type']);
        $this->assertSame('https://tara.example/new-own-account', $response['general_link']);
        $this->assertNotSame($transaction->id, $response['transaction']->id);
        $this->assertSame('old-product-'.$space->id, $transaction->fresh()->transaction_id);
        $this->assertSame($legacy->id, $transaction->fresh()->payment_gateway_setting_id);
        $this->assertSame('pending', $transaction->fresh()->status);
        $this->assertStringNotContainsString('old-shared-account', json_encode($response));
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/transactions/status') && $request['apiKey'] === 'legacy-key');
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/paymentlinks') && $request['apiKey'] === 'own-key');
    }

    public function test_public_payment_creation_with_missing_gateway_credentials_preserves_the_reference(): void
    {
        [, $order, $transaction, $legacy] = $this->taraAttempt(false);
        $transaction->update(['payment_gateway_setting_id' => null]);
        $legacy->delete();

        $response = app(PaymentService::class)->createPayment((string) $order->id, 'taramoney');

        $this->assertFalse($response['success']);
        $this->assertSame('old-product-'.$order->environment_id, $transaction->fresh()->transaction_id);
        Http::assertNothingSent();
    }

    public function test_retried_storefront_checkout_returns_standard_success_for_a_paid_legacy_attempt(): void
    {
        [$space, $order, $transaction] = $this->taraAttempt(true);
        $product = Product::withoutGlobalScopes()->create([
            'environment_id' => $space->id,
            'created_by' => $space->owner_id,
            'name' => 'Fixture course',
            'price' => 1000,
            'currency' => 'XAF',
            'status' => 'active',
        ]);
        DB::table('order_items')->insert([
            'order_id' => $order->id, 'product_id' => $product->id,
            'quantity' => 1, 'price' => 1000, 'total' => 1000,
        ]);
        $user = User::findOrFail($order->user_id);
        $ownGateway = PaymentGatewaySetting::withoutGlobalScopes()->where('environment_id', $space->id)->firstOrFail();
        Http::fake(['www.dklo.co/*' => Http::response([
            'status' => 'SUCCESS',
            'payload' => json_encode([
                'productId' => $transaction->transaction_id,
                'businessId' => 'legacy-business',
                'status' => 'SUCCESS', 'amount' => 1000, 'paymentId' => 'legacy-paid-fixture',
            ]),
        ])]);

        $this->postJson('/api/storefront/'.$space->id.'/checkout', [
            'name' => $user->name, 'email' => $user->email,
            'products' => [['id' => $product->id, 'quantity' => 1]],
            'payment_method' => $ownGateway->id,
            'billing_address' => 'Fixture address', 'billing_city' => 'Douala',
            'billing_state' => 'Littoral', 'billing_country' => 'CM',
        ])->assertOk()->assertJsonPath('success', true)
            ->assertJsonPath('data.payment_type', 'standard')
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.already_paid', true)
            ->assertJsonPath('data.order_id', $order->id)
            ->assertJsonPath('data.transaction_id', 'old-product-'.$space->id);

        $this->assertSame('completed', $transaction->fresh()->status);
        $this->assertDatabaseCount('orders', 1);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/paymentlinks'));
    }

    private function taraAttempt(bool $ownGateway): array
    {
        session()->forget('current_environment_id');
        Queue::fake();
        Http::preventStrayRequests();
        $provider = Environment::factory()->create(['is_centralized_payment_provider' => true]);
        $space = Environment::factory()->create(['country_code' => 'CM']);
        EnvironmentPaymentConfig::factory()->create(['environment_id' => $space->id, 'use_centralized_gateways' => true, 'is_active' => true]);
        $legacy = $this->gateway($provider, true);
        $legacy->update(['settings' => ['api_key' => 'legacy-key', 'business_id' => 'legacy-business']]);
        if ($ownGateway) {
            $own = $this->gateway($space, true);
            $own->update(['settings' => ['api_key' => 'own-key', 'business_id' => 'own-business']]);
        }
        $order = Order::withoutGlobalScopes()->create([
            'environment_id' => $space->id,
            'user_id' => $space->owner_id,
            'order_number' => 'ORD-legacy-'.$space->id,
            'status' => 'pending',
            'total_amount' => 1000,
            'currency' => 'XAF',
        ]);
        $transaction = Transaction::withoutGlobalScopes()->create([
            'environment_id' => $space->id,
            'order_id' => $order->id,
            'transaction_id' => 'old-product-'.$space->id,
            'payment_method' => 'taramoney',
            'payment_gateway_setting_id' => $legacy->id,
            'amount' => 1000,
            'total_amount' => 1000,
            'converted_amount' => 1000,
            'currency' => 'XAF',
            'status' => 'pending',
            'gateway_response' => ['generalLink' => 'https://tara.example/old-shared-account'],
        ]);
        session(['current_environment_id' => $space->id]);

        return [$space, $order, $transaction, $legacy];
    }

    private function stripeTransaction(): array
    {
        session()->forget('current_environment_id');
        $provider = Environment::factory()->create(['is_centralized_payment_provider' => true]);
        $space = Environment::factory()->create();
        EnvironmentPaymentConfig::factory()->create(['environment_id' => $space->id, 'use_centralized_gateways' => true, 'is_active' => true]);
        foreach ([$provider, $space] as $environment) {
            $gateway = PaymentGatewaySetting::withoutGlobalScopes()->forceCreate([
                'environment_id' => $environment->id,
                'gateway_name' => 'Stripe',
                'code' => 'stripe',
                'status' => true,
                'mode' => 'live',
                'settings' => [
                    'api_key' => 'sk_test_fixture',
                    'webhook_secret' => $environment->id === $space->id ? 'own-webhook-secret' : 'legacy-webhook-secret',
                ],
            ]);
        }
        $transaction = Transaction::withoutGlobalScopes()->create([
            'environment_id' => $space->id,
            'transaction_id' => 'public-stripe-'.$space->id,
            'gateway_transaction_id' => 'pi_own_account_'.$space->id,
            'payment_method' => 'stripe',
            'payment_gateway_setting_id' => $gateway->id,
            'amount' => 10,
            'total_amount' => 10,
            'currency' => 'USD',
            'status' => 'pending',
        ]);

        return [$space, $transaction];
    }

    private function stripeWebhook(Environment $space, string $type, array $object, string $secret): TestResponse
    {
        $payload = json_encode(['id' => 'evt_'.$space->id.str_replace('.', '_', $type), 'object' => 'event', 'type' => $type, 'data' => ['object' => $object]]);
        $timestamp = time();
        $signature = hash_hmac('sha256', $timestamp.'.'.$payload, $secret);

        return $this->call('POST', '/api/payments/transactions/webhook/stripe/'.$space->id, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => 't='.$timestamp.',v1='.$signature,
        ], $payload);
    }

    private function gateway(Environment $environment, bool $active): PaymentGatewaySetting
    {
        return PaymentGatewaySetting::withoutGlobalScopes()->forceCreate([
            'environment_id' => $environment->id,
            'gateway_name' => 'TaraMoney',
            'code' => 'taramoney',
            'status' => $active,
            'mode' => 'live',
            'settings' => ['api_key' => 'test-key', 'business_id' => 'test-business'],
        ]);
    }
}
