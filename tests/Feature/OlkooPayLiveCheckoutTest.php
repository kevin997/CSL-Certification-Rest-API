<?php

namespace Tests\Feature;

use App\Models\Environment;
use App\Models\Order;
use App\Models\PaymentGatewaySetting;
use App\Models\User;
use App\Payments\Olkoo\CheckoutRailClaim;
use App\Payments\Olkoo\LiveCheckout;
use App\Payments\Olkoo\LivePaymentClient;
use App\Payments\Olkoo\StorefrontCheckoutToken;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class OlkooPayLiveCheckoutTest extends TestCase
{
    private const DEPOSIT = '01234567-0000-4000-a000-000000000123';

    protected function setUp(): void
    {
        parent::setUp();
        if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== ':memory:') {
            $this->markTestSkipped('The local checkout fixture requires a disposable in-memory database.');
        }
        Artisan::call('migrate:fresh', ['--force' => true]);
    }

    public function test_guest_checkout_is_scoped_and_reuses_one_consent_and_reference(): void
    {
        [$order, $gateway, $other] = $this->orders();
        $rail = new class implements LivePaymentClient
        {
            public int $starts = 0;
            public int $reads = 0;
            public function ready(): bool { return true; }
            public function start(string $orderId, int $amountXaf, string $consentReference, string $phoneDigits, ?int $space = null): ?array
            {
                if (DB::transactionLevel() !== 0 || $amountXaf !== 2500 || ! Str::isUuid($consentReference)) {
                    throw new \LogicException('Missing durable checkout details');
                }
                $this->starts++;

                return ['reference' => '01234567-0000-4000-a000-000000000123', 'state' => 'checking'];
            }
            public function read(string $orderId, ?string $reference, ?int $space = null): ?array
            {
                $this->reads++;

                return ['reference' => $reference, 'state' => 'checking'];
            }
        };
        $this->instance(LivePaymentClient::class, $rail);
        $token = StorefrontCheckoutToken::issue($order);
        $params = [
            'checkout_token' => $token, 'payment_method' => 'olkoo_pay',
            'payment_data' => ['olkoo_confirmed' => true, 'olkoo_payer_phone' => '237600000000', 'olkoo_amount_xaf' => 2500],
        ];
        $this->postJson("/api/storefront/orders/{$other->id}/olkoo-checkout", $params)->assertForbidden();
        $this->postJson("/api/storefront/orders/{$order->id}/olkoo-checkout", array_replace($params, ['payment_method' => 'taramoney']))
            ->assertForbidden();
        $response = $this->postJson("/api/storefront/orders/{$order->id}/olkoo-checkout", $params);
        $this->assertSame(202, $response->status(), json_encode($response->json()));
        $response->assertJsonPath('data.payment_state', 'checking');
        $this->postJson("/api/storefront/orders/{$order->id}/olkoo-checkout", $params)->assertAccepted();
        $this->assertSame(1, $rail->starts);
        $this->assertSame(1, $rail->reads);
        $this->getJson("/api/storefront/orders/{$order->id}/olkoo-checkout", ['X-Olkoo-Checkout-Token' => $token])
            ->assertOk()->assertJsonPath('data.olkoo_payment_state', 'checking');
        $this->assertDatabaseHas('olkoo_pay_live_intents', ['order_id' => $order->id, 'deposit_reference' => self::DEPOSIT]);
        $this->assertDatabaseCount('transactions', 1);
        $this->assertFalse(CheckoutRailClaim::claim($order, 'taramoney'));
        $this->assertTrue(CheckoutRailClaim::claim($order, 'olkoo_pay'));
        $this->assertFalse(app(LiveCheckout::class)->available($gateway, $other->environment_id));
    }

    public function test_requires_explicit_consent_exact_amount_and_no_other_rail(): void
    {
        [$order, $gateway] = $this->orders();
        $rail = \Mockery::mock(LivePaymentClient::class);
        $rail->shouldReceive('ready')->andReturnTrue();
        $rail->shouldNotReceive('start');
        $rail->shouldNotReceive('read');
        $checkout = new LiveCheckout($rail);
        $request = ['olkoo_confirmed' => true, 'olkoo_payer_phone' => '237600000000', 'olkoo_amount_xaf' => 2500];
        $this->assertFalse($checkout->start($order, $gateway, array_replace($request, ['olkoo_amount_xaf' => 2499]))['success']);
        $this->assertFalse($checkout->start($order, $gateway, array_replace($request, ['olkoo_confirmed' => false]))['success']);
        $this->assertTrue(CheckoutRailClaim::claim($order, 'taramoney'));
        $this->assertFalse($checkout->start($order, $gateway, $request)['success']);
        $this->assertDatabaseCount('olkoo_pay_live_intents', 0);
        $this->assertDatabaseCount('transactions', 0);
    }

    public function test_pause_preserves_existing_provider_claim_but_allows_new_tara_orders(): void
    {
        foreach ([Order::TYPE_STOREFRONT, Order::TYPE_SALES_FORM] as $type) {
            [$pending, , $fresh] = $this->orders();
            $pending->type = $type;
            $pending->save();
            $fresh->type = $type;
            $fresh->save();
            $this->assertTrue(CheckoutRailClaim::claim($pending, 'olkoo_pay'));
            config(['olkoo-pay-live.checkout_enabled' => false, 'olkoo-pay-live.business_id' => null]);
            $this->assertFalse(CheckoutRailClaim::claim($pending, 'taramoney'));
            $this->assertFalse(CheckoutRailClaim::claim($pending, 'olkoo_pay'));
            $this->assertTrue(CheckoutRailClaim::claim($fresh, 'taramoney'));
            $this->assertDatabaseHas('olkoo_checkout_rail_claims', [
                'order_id' => $pending->id, 'gateway_code' => 'olkoo_pay',
            ]);
        }
    }

    private function orders(): array
    {
        $environment = Environment::factory()->create();
        $other = Environment::factory()->create();
        $buyer = User::factory()->create();
        config([
            'olkoo-pay-live.checkout_enabled' => true, 'olkoo-pay-live.webhook_enabled' => true,
            'olkoo-pay-live.environment_id' => $environment->id,
            'olkoo-pay-live.minimum_xaf' => 100, 'olkoo-pay-live.maximum_xaf' => 10000,
            'olkoo-pay-live.business_id' => (string) Str::uuid(), 'olkoo-pay-live.application_id' => (string) Str::uuid(),
            'olkoo-pay-live.webhook_key_version' => 1, 'olkoo-pay-live.webhook_secret_base64' => base64_encode(str_repeat('k', 32)),
        ]);
        $setting = PaymentGatewaySetting::withoutGlobalScopes()->forceCreate([
            'environment_id' => $environment->id, 'gateway_name' => 'olkoo_pay', 'code' => 'olkoo_pay',
            'display_name' => 'Olkoo Pay', 'status' => true, 'is_default' => false, 'mode' => 'live', 'settings' => [],
        ]);
        $make = fn (Environment $space): Order => Order::withoutGlobalScopes()->create([
            'environment_id' => $space->id, 'user_id' => $buyer->id, 'order_number' => 'ORD-'.Str::random(14),
            'type' => Order::TYPE_STOREFRONT, 'status' => 'pending', 'currency' => 'XAF', 'total_amount' => 2500,
            'payment_method' => 'olkoo_pay',
        ]);

        return [$make($environment), $setting, $make($other)];
    }
}
