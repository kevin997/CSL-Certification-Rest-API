<?php

namespace Tests\Feature\Payments;

use App\Models\Environment;
use App\Models\PaymentGatewaySetting;
use App\Services\Payments\BootCampsMarketplaceTaraCheckout;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class BootCampsMarketplaceTaraCheckoutTest extends TestCase
{
    use RefreshDatabase;

    private const ATTEMPT = '39df8e16-25af-42e1-a424-3d334946adb2';

    private const PROVIDER = 'https://www.dklo.co/api/tara';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config([
            'payments.marketplace.enable_staging_collection' => true,
            'payments.marketplace.return_url' => 'https://staging.example.test/return',
            'payments.marketplace.webhook_url' => 'https://staging.example.test/notify',
            'payments.marketplace.tara_checkout_hosts' => ['taramoney.com'],
        ]);
        $environment = Environment::factory()->create(['id' => 15]);
        PaymentGatewaySetting::withoutGlobalScopes()->forceCreate([
            'environment_id' => $environment->id,
            'gateway_name' => 'Tara',
            'code' => 'taramoney',
            'display_name' => 'Tara',
            'mode' => 'sandbox',
            'status' => true,
            'sort_order' => 0,
            'settings' => [
                'test_mode' => true,
                'test_api_key' => 'sandbox-fixture-key',
                'test_business_id' => 'sandbox-fixture-merchant',
            ],
        ]);
    }

    public function test_accepts_only_authorized_successful_hosted_link_variants(): void
    {
        $allowed = 'https://taramoney.com/pay/fixture';
        Http::fake([
            self::PROVIDER.'/paymentlinks' => Http::sequence()
                ->push(['status' => 'success', 'paymentUrl' => $allowed])
                ->push(['status' => 'SUCCESS', 'paymentLink' => $allowed])
                ->push(['status' => 'FAILURE', 'paymentLink' => $allowed])
                ->push(['status' => 'SUCCESS', 'paymentUrl' => 'https://unrelated.example.test/pay/fixture']),
        ]);
        $service = app(BootCampsMarketplaceTaraCheckout::class);
        $this->assertSame($allowed, $service->start(self::ATTEMPT, 600, 'XAF')['payment_url'] ?? null);
        $this->assertSame($allowed, $service->start('37d861ad-3161-45fa-8233-907ed4cc053f', 600, 'XAF')['payment_url'] ?? null);
        $this->assertSame('pending', $service->start('9469cb0b-f98c-44d6-acaa-7daca3692e82', 600, 'XAF')['status']);
        $this->assertSame('pending', $service->start('c6d74468-7bdd-4b36-85e3-d36814a9f7d6', 600, 'XAF')['status']);
        Http::assertSentCount(4);
    }

    public function test_a_durable_attempt_uses_one_provider_session_and_verifies_exact_payment(): void
    {
        Http::fake([
            self::PROVIDER.'/paymentlinks' => Http::response([
                'status' => 'SUCCESS', 'generalLink' => 'https://taramoney.com/pay/fixture',
            ]),
            self::PROVIDER.'/transactions/status' => Http::response($this->receipt()),
        ]);
        $service = app(BootCampsMarketplaceTaraCheckout::class);
        $transport = str_repeat('a', 32);
        config(['payments.marketplace.transport_secret' => $transport]);
        $ready = $this->withToken($transport)->postJson('/api/internal/marketplace/collection/start', [
            'attempt_id' => self::ATTEMPT, 'amount_minor' => 600, 'currency' => 'XAF',
        ])->assertOk()->json();
        $this->assertSame([
            'status' => 'ready', 'attempt_id' => self::ATTEMPT, 'amount_minor' => 600,
            'currency' => 'XAF', 'payment_url' => 'https://taramoney.com/pay/fixture',
        ], $ready);
        $this->assertSame($ready, $service->start(self::ATTEMPT, 600, 'XAF'));
        $this->assertSame('conflict', $service->start(self::ATTEMPT, 601, 'XAF')['status']);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->url() === self::PROVIDER.'/paymentlinks'
            && $request['productId'] === 'kursa-marketplace-'.self::ATTEMPT
            && $request['productPrice'] === 600
            && $request['apiKey'] === 'sandbox-fixture-key'
            && $request['businessId'] === 'sandbox-fixture-merchant'
            && $request['webHookUrl'] === 'https://staging.example.test/notify');
        $verified = $this->withToken($transport)->postJson('/api/internal/marketplace/collection/readback', [
            'attempt_id' => self::ATTEMPT,
        ])->assertOk()->json();
        $this->assertSame([
            'status' => 'verified', 'attempt_id' => self::ATTEMPT, 'amount_minor' => 600,
            'currency' => 'XAF', 'provider_payment_id' => 'fixture-payment-id',
        ], $verified);
        $this->assertSame($verified, $service->readback(self::ATTEMPT));
        Http::assertSentCount(2);
        $this->assertDatabaseHas('marketplace_collection_attempts', ['id' => self::ATTEMPT, 'provider_payment_id' => 'fixture-payment-id']);
    }

    public function test_ambiguous_initiation_never_repeats_and_can_be_reconciled_by_readback(): void
    {
        Http::fake([
            self::PROVIDER.'/paymentlinks' => Http::failedConnection(),
            self::PROVIDER.'/transactions/status' => Http::response($this->receipt()),
        ]);
        $service = app(BootCampsMarketplaceTaraCheckout::class);
        $this->assertSame('pending', $service->start(self::ATTEMPT, 600, 'XAF')['status']);
        $this->assertSame('pending', $service->start(self::ATTEMPT, 600, 'XAF')['status']);
        Http::assertSentCount(1);
        $this->assertSame('verified', $service->readback(self::ATTEMPT)['status']);
        Http::assertSentCount(2);
    }

    public function test_an_untrusted_redirect_or_inexact_receipt_never_advances(): void
    {
        $sequence = Http::sequence()
            ->push($this->receipt(['amount' => '600.9']))
            ->push($this->receipt(['businessId' => 'other-merchant']))
            ->push($this->receipt(['currency' => 'USD']))
            ->push($this->receipt(['currency' => null]))
            ->push($this->receipt(['productId' => 'other-product']))
            ->push($this->receipt(['paymentId' => '']))
            ->push($this->receipt(['status' => 'PENDING']));
        Http::fake([
            self::PROVIDER.'/paymentlinks' => Http::response([
                'status' => 'SUCCESS', 'generalLink' => 'https://unrelated.example.test/pay',
            ]),
            self::PROVIDER.'/transactions/status' => $sequence,
            self::PROVIDER.'/paid/transactionlist' => Http::response(['transactionList' => []]),
        ]);
        $service = app(BootCampsMarketplaceTaraCheckout::class);
        $this->assertSame('pending', $service->start(self::ATTEMPT, 600, 'XAF')['status']);
        for ($i = 0; $i < 7; $i++) {
            $pending = $service->readback(self::ATTEMPT);
            $this->assertSame('pending', $pending['status']);
            $this->assertArrayNotHasKey('provider_payment_id', $pending);
        }
        $this->assertDatabaseHas('marketplace_collection_attempts', ['id' => self::ATTEMPT, 'provider_payment_id' => null]);
    }

    public function test_runtime_and_currency_gates_fail_closed_without_provider_calls(): void
    {
        Http::fake();
        $service = app(BootCampsMarketplaceTaraCheckout::class);
        $this->assertSame('unavailable', $service->start(self::ATTEMPT, 600, 'USD')['status']);
        $this->assertSame('unavailable', $service->start(self::ATTEMPT, 0, 'XAF')['status']);
        $this->assertSame('unavailable', $service->readback(self::ATTEMPT)['status']);
        app()->instance('env', 'production');
        $this->assertSame('unavailable', $service->start(self::ATTEMPT, 600, 'XAF')['status']);
        Http::assertNothingSent();
        $this->assertDatabaseCount('marketplace_collection_attempts', 0);
    }

    public function test_one_provider_payment_cannot_fund_two_attempts(): void
    {
        $second = '37d861ad-3161-45fa-8233-907ed4cc053f';
        Http::fake([
            self::PROVIDER.'/paymentlinks' => Http::response(['status' => 'SUCCESS', 'generalLink' => 'https://taramoney.com/pay/fixture']),
            self::PROVIDER.'/transactions/status' => Http::sequence()
                ->push($this->receipt())
                ->push($this->receipt(['productId' => 'kursa-marketplace-'.$second])),
        ]);
        $service = app(BootCampsMarketplaceTaraCheckout::class);
        $service->start(self::ATTEMPT, 600, 'XAF');
        $service->start($second, 600, 'XAF');
        $this->assertSame('verified', $service->readback(self::ATTEMPT)['status']);
        $this->assertSame('pending', $service->readback($second)['status']);
        $this->assertDatabaseHas('marketplace_collection_attempts', ['id' => $second, 'provider_payment_id' => null]);
    }

    public function test_hosted_checkout_accepts_omitted_currency_only_from_the_bound_merchant(): void
    {
        $row = ['productId' => 'kursa-marketplace-'.self::ATTEMPT, 'dailyAmount' => '600.00', 'identifier' => 'hosted-receipt'];
        Http::fake([
            self::PROVIDER.'/paymentlinks' => Http::response(['status' => 'SUCCESS', 'generalLink' => 'https://taramoney.com/pay/fixture']),
            self::PROVIDER.'/transactions/status' => Http::response(['status' => 'FAILURE', 'message' => 'PAYMENT_FOR_TRANSACTION_NOT_FOUND']),
            self::PROVIDER.'/paid/transactionlist' => Http::sequence()
                ->push(['transactionList' => [$row]])
                ->push(['transactionList' => [$row + ['businessId' => 'other-merchant']]])
                ->push(['transactionList' => [$row + ['businessId' => 'sandbox-fixture-merchant', 'currency' => 'USD']]])
                ->push(['transactionList' => [array_replace($row, ['businessId' => 'sandbox-fixture-merchant', 'dailyAmount' => '599'])]])
                ->push(['transactionList' => [$row + ['businessId' => 'sandbox-fixture-merchant']]]),
        ]);
        $s = app(BootCampsMarketplaceTaraCheckout::class);
        $this->assertSame('ready', $s->start(self::ATTEMPT, 600, 'XAF')['status']);
        $this->assertSame('pending', $s->readback(self::ATTEMPT)['status']);
        $this->assertSame('pending', $s->readback(self::ATTEMPT)['status']);
        $this->assertSame('pending', $s->readback(self::ATTEMPT)['status']);
        $this->assertSame('pending', $s->readback(self::ATTEMPT)['status']);
        $this->assertSame('hosted-receipt', $s->readback(self::ATTEMPT)['provider_payment_id']);
    }

    public function test_the_existing_status_api_can_prove_the_exact_hosted_xaf_amount_without_a_currency_field(): void
    {
        $receipt = $this->receipt();
        $payment = json_decode($receipt['payload'], true, flags: JSON_THROW_ON_ERROR);
        unset($payment['currency']);
        $receipt['payload'] = json_encode($payment, JSON_THROW_ON_ERROR);
        Http::fake([
            self::PROVIDER.'/paymentlinks' => Http::response(['status' => 'SUCCESS', 'generalLink' => 'https://taramoney.com/pay/fixture']),
            self::PROVIDER.'/transactions/status' => Http::response($receipt),
            self::PROVIDER.'/paid/transactionlist' => Http::response(['transactionList' => []]),
        ]);
        $s = app(BootCampsMarketplaceTaraCheckout::class);
        $this->assertSame('ready', $s->start(self::ATTEMPT, 600, 'XAF')['status']);
        $this->assertSame('verified', $s->readback(self::ATTEMPT)['status']);
        Http::assertSentCount(2);
    }

    public function test_notification_only_triggers_authoritative_verification(): void
    {
        Http::fake([
            self::PROVIDER.'/paymentlinks' => Http::response(['status' => 'SUCCESS', 'generalLink' => 'https://taramoney.com/pay/fixture']),
            self::PROVIDER.'/transactions/status' => Http::response($this->receipt(['status' => 'PENDING'])),
        ]);
        $s = app(BootCampsMarketplaceTaraCheckout::class);
        $s->start(self::ATTEMPT, 600, 'XAF');
        $path = '/api/marketplace/sandbox/tara-notification';
        $this->postJson($path, ['productId' => 'kursa-marketplace-'.self::ATTEMPT, 'status' => 'SUCCESS', 'amount' => 600])
            ->assertNoContent();
        $this->postJson($path, ['productId' => 'kursa-marketplace-'.self::ATTEMPT, 'status' => 'SUCCESS'])
            ->assertNoContent();
        Http::assertSentCount(2);
        $this->assertDatabaseHas('marketplace_collection_attempts', ['id' => self::ATTEMPT, 'provider_payment_id' => null]);
    }

    private function receipt(array $overrides = []): array
    {
        return ['status' => 'SUCCESS', 'payload' => json_encode(array_replace([
            'status' => 'SUCCESS',
            'productId' => 'kursa-marketplace-'.self::ATTEMPT,
            'businessId' => 'sandbox-fixture-merchant',
            'paymentId' => 'fixture-payment-id',
            'amount' => '600',
            'currency' => 'XAF',
        ], $overrides), JSON_THROW_ON_ERROR)];
    }
}
