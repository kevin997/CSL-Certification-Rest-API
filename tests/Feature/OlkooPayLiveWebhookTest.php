<?php

namespace Tests\Feature;

use App\Services\Payments\WebhookProcessor;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

final class OlkooPayLiveWebhookTest extends TestCase
{
    private const BUSINESS = '01234567-0000-4000-a000-000000000001';
    private const APP = '01234567-0000-4000-a000-000000000002';
    private const EVENT = '01234567-0000-4000-a000-000000000003';
    private const DEPOSIT = '01234567-0000-4000-a000-000000000004';
    private const CONSENT = '01234567-0000-4000-a000-000000000005';
    private const SECRET = '0123456789abcdef0123456789abcdef';
    private const PATH = '/api/webhooks/olkoo-pay/live';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-04T15:02:00Z');
        config([
            'olkoo-pay-live.webhook_enabled' => true,
            'olkoo-pay-live.environment_id' => 15,
            'olkoo-pay-live.business_id' => self::BUSINESS,
            'olkoo-pay-live.application_id' => self::APP,
            'olkoo-pay-live.webhook_key_version' => 1,
            'olkoo-pay-live.webhook_secret_base64' => base64_encode(self::SECRET),
        ]);
        Schema::create('environments', function (Blueprint $table): void {
            $table->id();
            $table->string('primary_domain')->nullable();
            $table->json('additional_domains')->nullable();
            $table->boolean('is_active')->default(true);
            $table->softDeletes();
        });
        Schema::create('orders', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('environment_id');
            $table->string('payment_method');
            $table->char('currency', 3);
            $table->string('type');
            $table->string('status');
            $table->decimal('total_amount', 12, 2);
            $table->softDeletes();
        });
        Schema::create('transactions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('environment_id');
            $table->unsignedBigInteger('merchant_environment_id');
            $table->unsignedBigInteger('order_id');
            $table->string('payment_method');
            $table->string('purpose');
            $table->string('status');
            $table->uuid('gateway_transaction_id')->nullable();
            $table->char('currency', 3);
            $table->char('expected_currency', 3);
            $table->decimal('total_amount', 12, 2);
            $table->decimal('expected_amount', 12, 2);
            $table->decimal('converted_amount', 12, 2);
            $table->softDeletes();
        });
        $migration = require database_path('migrations/2026_12_04_161000_create_olkoo_pay_live_intents.php');
        $migration->up();
        DB::table('orders')->insert([
            'id' => 101, 'environment_id' => 15, 'payment_method' => 'olkoo_pay',
            'currency' => 'XAF', 'type' => 'sales_form', 'status' => 'pending', 'total_amount' => 2500,
        ]);
        DB::table('transactions')->insert([
            'id' => 201, 'order_id' => 101, 'environment_id' => 15, 'merchant_environment_id' => 15,
            'payment_method' => 'olkoo_pay', 'purpose' => 'course_sale', 'status' => 'pending',
            'currency' => 'XAF', 'expected_currency' => 'XAF', 'total_amount' => 2500, 'expected_amount' => 2500,
            'gateway_transaction_id' => self::DEPOSIT, 'converted_amount' => 2500,
        ]);
        DB::table('olkoo_pay_live_intents')->insert([
            'order_id' => 101, 'transaction_id' => 201, 'environment_id' => 15, 'business_id' => self::BUSINESS,
            'application_id' => self::APP, 'consent_reference' => self::CONSENT,
            'deposit_reference' => self::DEPOSIT, 'amount_minor' => 2500, 'currency' => 'XAF',
            'source_amount_minor' => 2500, 'source_currency' => 'XAF',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_applies_exact_live_course_payment_through_existing_settlement_exactly_once(): void
    {
        $processor = Mockery::mock(WebhookProcessor::class);
        $this->instance(WebhookProcessor::class, $processor);
        $processor->shouldReceive('settle')->once()->withArgs(fn ($transaction, $outcome, $status, $payload, $notes, $opts) =>
            $transaction->id === 201 && $outcome === 'completed' && $status === 'completed'
            && $payload['amount'] === '2500' && $payload['currency'] === 'XAF'
            && $opts['provider_event_id'] === self::EVENT && $opts['gateway_environment_id'] === 15)->andReturn('processed');
        $this->send()->assertNoContent();
        $this->send()->assertNoContent();
        $this->send(['type' => 'payment.provider_rejected'])->assertConflict();
        $this->assertDatabaseCount('olkoo_pay_live_receipts', 1);
    }

    public function test_denies_unsigned_test_cross_space_wrong_reference_or_wrong_amount(): void
    {
        $processor = Mockery::mock(WebhookProcessor::class);
        $processor->shouldNotReceive('settle');
        $this->instance(WebhookProcessor::class, $processor);
        $this->postJson(self::PATH, [])->assertUnauthorized();
        $this->send(prefix: 'olkoo-pay:merchant-webhook:v1')->assertUnauthorized();
        $this->send(['environment' => 'TEST'])->assertUnprocessable();
        $this->send(['tenantId' => 'kursa:live:space:16'])->assertNotFound();
        $this->send(['depositReference' => self::CONSENT])->assertConflict();
        $this->send(['amountMinor' => 2501])->assertNotFound();
        DB::table('orders')->where('id', 101)->update(['total_amount' => 2501]);
        $this->send()->assertConflict();
        $this->assertDatabaseCount('olkoo_pay_live_receipts', 0);
    }

    public function test_recovers_a_lost_reply_using_original_consent_and_never_processes_when_off(): void
    {
        $processor = Mockery::mock(WebhookProcessor::class);
        $processor->shouldReceive('settle')->once()->andReturn('processed');
        $this->instance(WebhookProcessor::class, $processor);
        DB::table('olkoo_pay_live_intents')->where('order_id', 101)->update(['deposit_reference' => null]);
        $this->send(['consentReference' => self::APP])->assertNotFound();
        $this->send()->assertNoContent();
        $this->assertDatabaseHas('olkoo_pay_live_intents', ['order_id' => 101, 'deposit_reference' => self::DEPOSIT]);
        config(['olkoo-pay-live.webhook_enabled' => false]);
        $this->send()->assertNotFound();
    }

    private function send(array $changes = [], string $prefix = 'olkoo-pay:merchant-live-webhook:v1')
    {
        $event = array_replace([
            'id' => self::EVENT, 'environment' => 'LIVE', 'schemaVersion' => 1, 'tenantId' => 'kursa:live:space:15',
            'businessId' => self::BUSINESS, 'applicationId' => self::APP, 'orderId' => '101',
            'depositReference' => self::DEPOSIT, 'consentReference' => self::CONSENT, 'amountMinor' => 2500, 'currency' => 'XAF',
            'type' => 'payment.provider_confirmed',
        ], $changes);
        $raw = json_encode($event, JSON_THROW_ON_ERROR);
        $timestamp = (string) now()->timestamp;
        $signature = rtrim(strtr(base64_encode(hash_hmac('sha256',
            $prefix."\n".$timestamp."\n1\n".self::EVENT."\n".$raw, self::SECRET, true)), '+/', '-_'), '=');

        return $this->call('POST', self::PATH, [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            'HTTP_OLKOO_EVENT_ID' => self::EVENT, 'HTTP_OLKOO_EVENT_TIMESTAMP' => $timestamp,
            'HTTP_OLKOO_EVENT_KEY_VERSION' => '1', 'HTTP_OLKOO_EVENT_SIGNATURE' => $signature,
        ], $raw);
    }
}
