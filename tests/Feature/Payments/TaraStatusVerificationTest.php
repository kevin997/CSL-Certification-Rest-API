<?php

namespace Tests\Feature\Payments;

use App\Models\AuditLog;
use App\Models\Environment;
use App\Models\PaymentGatewaySetting;
use App\Models\Transaction;
use App\Models\User;
use App\Services\PaymentGateways\TaraMoneyGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TaraStatusVerificationTest extends TestCase
{
    use RefreshDatabase;

    private PaymentGatewaySetting $settings;

    private Transaction $transaction;

    protected function setUp(): void
    {
        parent::setUp();

        $owner = User::factory()->create();
        $environment = Environment::create([
            'name' => 'Test Environment',
            'primary_domain' => 'tara.example.com',
            'slug' => 'tara-test',
            'owner_id' => $owner->id,
        ]);
        $this->settings = PaymentGatewaySetting::create([
            'environment_id' => $environment->id,
            'gateway_name' => 'TaraMoney',
            'code' => 'taramoney',
            'status' => true,
            'mode' => 'sandbox',
            'settings' => ['api_key' => 'test-key', 'business_id' => 'test-business'],
        ]);
        $this->transaction = Transaction::create([
            'transaction_id' => 'TXN-tara-test',
            'environment_id' => $environment->id,
            'payment_gateway_setting_id' => $this->settings->id,
            'amount' => 4.28,
            'total_amount' => 5.10,
            'currency' => 'USD',
            'expected_amount' => 4.28,
            'expected_currency' => 'USD',
            'converted_amount' => 2992.34,
            'status' => Transaction::STATUS_PENDING,
        ]);
    }

    public function test_unavailable_exchange_rate_does_not_initiate_a_tara_charge(): void
    {
        $this->transaction->update(['currency' => 'NGN', 'total_amount' => 2500, 'converted_amount' => null]);
        Http::fake([
            'https://open.er-api.com/*' => Http::response([], 503),
            'https://www.dklo.co/api/tara/*' => Http::response(['status' => 'SUCCESS']),
        ]);
        $gateway = new TaraMoneyGateway;
        $gateway->initialize($this->settings);

        $this->assertFalse($gateway->createPayment($this->transaction)['success']);
        $this->assertFalse($gateway->createMobileMoneyPayment($this->transaction, ['phoneNumber' => '237600000000'])['success']);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'www.dklo.co'));
    }

    public function test_exact_xaf_checkout_persists_the_amount_needed_to_verify_payment(): void
    {
        $this->transaction->update([
            'currency' => 'XAF', 'total_amount' => 2500, 'expected_currency' => 'XAF',
            'expected_amount' => 2500, 'converted_amount' => null,
        ]);
        Http::preventStrayRequests();
        Http::fake([
            'https://www.dklo.co/api/tara/paymentlinks' => Http::response([
                'status' => 'SUCCESS', 'generalLink' => 'https://taramoney.com/pay/test-fixture',
            ]),
            'https://www.dklo.co/api/tara/transactions/status' => Http::response([
                'status' => 'SUCCESS',
                'payload' => json_encode([
                    'status' => 'SUCCESS', 'productId' => 'TXN-tara-test',
                    'businessId' => 'test-business', 'paymentId' => 'payment-test', 'amount' => '2500',
                ]),
            ]),
        ]);
        $gateway = new TaraMoneyGateway;
        $gateway->initialize($this->settings);

        $this->assertTrue($gateway->createPayment($this->transaction)['success']);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/paymentlinks') && $request['productPrice'] === 2500);
        $this->assertSame(2500.0, (float) $this->transaction->fresh()->converted_amount);
        $this->assertTrue($gateway->verifyPayment($this->transaction->transaction_id)['verified']);
    }

    public function test_checkout_charge_is_derived_from_the_pinned_xaf_amount_not_the_order_currency(): void
    {
        $this->transaction->forceFill(['target_currency' => 'XAF', 'converted_amount' => 2992.34]);
        $this->assertSame(['currency' => 'XAF', 'amount' => 2992], TaraMoneyGateway::checkoutCharge($this->transaction));
        $this->transaction->forceFill(['target_currency' => 'USD']);
        $this->assertNull(TaraMoneyGateway::checkoutCharge($this->transaction));
        $this->assertNull(TaraMoneyGateway::checkoutCharge(null));
    }

    public function test_hosted_order_requests_tenant_success_and_failure_urls_separately_from_the_webhook(): void
    {
        $environment = Environment::findOrFail($this->transaction->environment_id);
        $environment->update(['domain_verified_at' => now()]);
        $this->transaction->forceFill([
            'order_id' => 781,
            'currency' => 'XAF',
            'total_amount' => 4200,
        ]);
        $secondTenant = Environment::factory()->create();
        $this->settings->forceFill(['environment_id' => $secondTenant->id]);
        Http::preventStrayRequests();
        Http::fake(['https://www.dklo.co/api/tara/paymentlinks' => Http::response([
            'status' => 'SUCCESS', 'generalLink' => 'https://taramoney.com/pay/test-fixture',
        ])]);

        $gateway = new TaraMoneyGateway;
        $gateway->initialize($this->settings);
        $gateway->createPayment($this->transaction, [
            'return_url' => 'https://unexpected.example.test/return',
            'failure_url' => 'https://unexpected.example.test/error',
        ]);

        Http::assertSent(function ($request) use ($environment, $secondTenant) {
            $success = parse_url((string) ($request->data()['successUrl'] ?? ''));
            parse_str($success['query'] ?? '', $query);
            $error = parse_url((string) ($request->data()['errorUrl'] ?? ''));
            $webhook = parse_url((string) $request['webHookUrl']);

            return $request->url() === 'https://www.dklo.co/api/tara/paymentlinks'
                && ! array_key_exists('returnUrl', $request->data())
                && ($success['scheme'] ?? null) === 'https'
                && ($success['host'] ?? null) === 'tara.example.com'
                && ($success['path'] ?? null) === '/checkout/'.$environment->id.'/success'
                && $query === ['order' => '781', 'transaction' => 'TXN-tara-test', 'gateway' => 'taramoney']
                && ($error['host'] ?? null) === 'tara.example.com'
                && ($error['path'] ?? null) === '/checkout/'.$environment->id.'/failure'
                && ($webhook['scheme'] ?? null) === 'https'
                && str_ends_with($webhook['path'] ?? '', '/taramoney/'.$secondTenant->id);
        });
        $this->assertSame(Transaction::STATUS_PENDING, $this->transaction->fresh()->status);
        $this->assertNull($this->transaction->fresh()->paid_at);
    }

    public function test_non_order_hosted_checkout_preserves_explicit_server_return_and_error_destinations(): void
    {
        $this->transaction->forceFill(['currency' => 'XAF', 'total_amount' => 4200]);
        Http::preventStrayRequests();
        Http::fake(['https://www.dklo.co/api/tara/paymentlinks' => Http::response([
            'status' => 'SUCCESS', 'generalLink' => 'https://taramoney.com/pay/test-fixture',
        ])]);

        $gateway = new TaraMoneyGateway;
        $gateway->initialize($this->settings);
        $gateway->createPayment($this->transaction, [
            'return_url' => 'https://existing.example.test/return?checkout_id=fixture',
            'cancel_url' => 'https://existing.example.test/cancel?checkout_id=fixture',
        ]);

        Http::assertSent(fn ($r) => $r['successUrl'] === 'https://existing.example.test/return?checkout_id=fixture'
            && $r['errorUrl'] === 'https://existing.example.test/cancel?checkout_id=fixture'
            && ! array_key_exists('returnUrl', $r->data()));
    }

    private function verify(array $providerPayload, string $outerStatus = 'SUCCESS'): array
    {
        Http::fake(['www.dklo.co/*' => Http::response([
            'status' => $outerStatus,
            'transactionId' => 'provider-txn',
            'payload' => json_encode($providerPayload),
        ])]);

        $gateway = new TaraMoneyGateway;
        $gateway->initialize($this->settings);

        return $gateway->verifyPayment($this->transaction->transaction_id);
    }

    private function paidPayload(): array
    {
        return [
            'businessId' => 'test-business',
            'productId' => 'TXN-tara-test',
            'paymentId' => 'payment-1',
            'amount' => '2992',
            'status' => 'SUCCESS',
        ];
    }

    public function test_provider_confirmed_payment_is_normalized_after_validating_xaf_amount(): void
    {
        $result = $this->verify($this->paidPayload());

        $this->assertTrue($result['verified']);
        $this->assertSame('success', $result['status']);
        $this->assertSame(2992, $result['paid_amount_xaf']);
        $this->assertSame(4.28, $result['amount']);
        $this->assertSame('USD', $result['currency']);
    }

    public function test_wrong_business_product_or_amount_cannot_verify(): void
    {
        foreach ([
            ['businessId' => 'other-business'],
            ['productId' => 'other-product'],
            ['amount' => '2500'],
        ] as $change) {
            $result = $this->verify(array_replace($this->paidPayload(), $change));
            $this->assertFalse($result['verified']);
        }
    }

    public function test_payment_links_are_verified_from_the_paid_collection_list_when_status_lookup_fails(): void
    {
        Http::fake([
            'www.dklo.co/api/tara/transactions/status' => Http::response([
                'status' => 'ERROR',
                'message' => 'PAYMENT_FOR_TRANSACTION_NOT_FOUND',
            ]),
            'www.dklo.co/api/tara/paid/transactionlist' => Http::response([
                'transactionList' => [[
                    'productId' => 'TXN-tara-test',
                    'dailyAmount' => 2992,
                    'identifier' => '462325112',
                    'collectionStatus' => 'PAID',
                ]],
            ]),
        ]);

        $gateway = new TaraMoneyGateway;
        $gateway->initialize($this->settings);
        $result = $gateway->verifyPayment($this->transaction->transaction_id);

        $this->assertTrue($result['verified']);
        $this->assertSame('success', $result['status']);
        $this->assertSame('462325112', $result['paymentId']);
        $this->assertSame(2992, $result['paid_amount_xaf']);
        $this->assertSame('paid_collection_list', $result['verified_via']);
    }

    public function test_paid_collection_list_still_rejects_a_wrong_amount(): void
    {
        Http::fake([
            'www.dklo.co/api/tara/transactions/status' => Http::response([
                'status' => 'ERROR',
                'message' => 'PAYMENT_FOR_TRANSACTION_NOT_FOUND',
            ]),
            'www.dklo.co/api/tara/paid/transactionlist' => Http::response([
                'transactionList' => [[
                    'productId' => 'TXN-tara-test',
                    'dailyAmount' => 2500,
                    'identifier' => '462325112',
                ]],
            ]),
        ]);

        $gateway = new TaraMoneyGateway;
        $gateway->initialize($this->settings);
        $result = $gateway->verifyPayment($this->transaction->transaction_id);

        $this->assertFalse($result['verified']);
    }

    public function test_pending_provider_status_does_not_verify_payment(): void
    {
        $result = $this->verify(array_replace($this->paidPayload(), ['status' => 'PENDING']));

        $this->assertFalse($result['verified']);
        $this->assertSame('pending', $result['status']);
    }

    public function test_pending_payment_command_reconciles_confirmed_tara_payment(): void
    {
        Http::fake(['www.dklo.co/*' => Http::response([
            'status' => 'SUCCESS',
            'transactionId' => 'provider-txn',
            'payload' => json_encode($this->paidPayload()),
        ])]);

        $this->artisan('payments:verify-pending')->assertSuccessful();

        $this->assertSame(Transaction::STATUS_COMPLETED, $this->transaction->fresh()->status);
        $this->assertDatabaseHas('provider_events', [
            'gateway' => 'taramoney',
            'provider_event_id' => 'payment-1',
            'status' => 'processed',
        ]);
    }

    public function test_pending_payment_checks_back_off_as_the_transaction_ages(): void
    {
        $this->transaction->forceFill(['created_at' => now()->subDays(2)])->saveQuietly();
        Http::fake(['www.dklo.co/*' => Http::response([
            'status' => 'SUCCESS',
            'payload' => json_encode(array_replace($this->paidPayload(), ['status' => 'PENDING'])),
        ])]);

        $this->artisan('payments:verify-pending')->assertSuccessful();
        Http::assertSentCount(1);
        $this->assertNotNull($this->transaction->fresh()->last_verification_attempt_at);

        $this->artisan('payments:verify-pending')->assertSuccessful();
        Http::assertSentCount(1);

        $this->transaction->forceFill(['last_verification_attempt_at' => now()->subHours(7)])->saveQuietly();
        $this->artisan('payments:verify-pending')->assertSuccessful();
        Http::assertSentCount(2);
        $this->assertSame(0, AuditLog::where('action', 'verify_payment')->count());
    }

    public function test_recent_pending_payment_uses_shorter_retry_intervals(): void
    {
        $this->transaction->forceFill([
            'created_at' => now()->subHours(2),
            'last_verification_attempt_at' => now()->subMinutes(10),
        ])->saveQuietly();
        Http::fake(['www.dklo.co/*' => Http::response([
            'status' => 'SUCCESS',
            'payload' => json_encode(array_replace($this->paidPayload(), ['status' => 'PENDING'])),
        ])]);

        $this->artisan('payments:verify-pending')->assertSuccessful();
        Http::assertNothingSent();

        $this->transaction->forceFill(['created_at' => now()->subMinutes(20)])->saveQuietly();
        $this->artisan('payments:verify-pending')->assertSuccessful();
        Http::assertSentCount(1);
    }

    public function test_unsigned_webhook_is_settled_only_after_provider_confirmation(): void
    {
        Http::fake(['www.dklo.co/*' => Http::response([
            'status' => 'SUCCESS',
            'payload' => json_encode($this->paidPayload()),
        ])]);

        $this->postJson('/api/payments/transactions/webhook/taramoney/'.$this->settings->environment_id, $this->paidPayload())
            ->assertSuccessful();

        $this->assertSame(Transaction::STATUS_COMPLETED, $this->transaction->fresh()->status);
    }

    public function test_spoofed_success_webhook_cannot_settle_without_matching_provider_payment(): void
    {
        Http::fake(['www.dklo.co/*' => Http::response([
            'status' => 'SUCCESS',
            'payload' => json_encode(array_replace($this->paidPayload(), ['amount' => '2000'])),
        ])]);

        $this->postJson('/api/payments/transactions/webhook/taramoney/'.$this->settings->environment_id, $this->paidPayload())
            ->assertStatus(409);

        $this->assertSame(Transaction::STATUS_PENDING, $this->transaction->fresh()->status);
    }
}
