<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class OlkooPayTestWebhookTest extends TestCase
{
    private const BUSINESS = '01234567-0000-4000-a000-000000000001';

    private const APP = '01234567-0000-4000-a000-000000000002';

    private const EVENT = '01234567-0000-4000-a000-000000000003';

    private const INTENT = '01234567-0000-4000-a000-000000000004';

    private const OTHER = '01234567-0000-4000-a000-000000000005';

    private const SECRET = '0123456789abcdef0123456789abcdef';

    private const PATH = '/api/webhooks/olkoo-pay/test';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-04T15:02:00Z');
        config([
            'olkoo-pay-webhook.enabled' => true,
            'olkoo-pay-webhook.environment_id' => 15,
            'olkoo-pay-webhook.business_id' => self::BUSINESS,
            'olkoo-pay-webhook.application_id' => self::APP,
            'olkoo-pay-webhook.key_version' => 1,
            'olkoo-pay-webhook.secret_base64' => base64_encode(self::SECRET),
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
            $table->string('currency');
            $table->string('type');
            $table->string('status');
            $table->decimal('total_amount', 12, 2);
        });
        $migration = require database_path('migrations/2026_12_04_152000_create_olkoo_pay_test_webhook_tables.php');
        $migration->up();
        DB::table('orders')->insert([
            'id' => 101, 'environment_id' => 15, 'payment_method' => 'olkoo_pay_test',
            'currency' => 'XAF', 'type' => 'sales_form', 'status' => 'pending', 'total_amount' => 2500,
        ]);
        DB::table('olkoo_pay_test_intents')->insert([
            'intent_id' => self::INTENT, 'environment_id' => 15, 'order_id' => 101, 'business_id' => self::BUSINESS,
            'application_id' => self::APP, 'amount_minor' => 2500, 'currency' => 'XAF',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_accepts_matching_test_confirmation_once_without_activating_the_order(): void
    {
        $this->send($this->event())->assertNoContent();
        $this->send($this->event())->assertNoContent();
        $this->assertDatabaseCount('olkoo_pay_test_webhook_events', 1);
        $this->assertDatabaseHas('orders', ['id' => 101, 'status' => 'pending', 'payment_method' => 'olkoo_pay_test']);
        $this->send($this->event(['id' => self::OTHER]))->assertConflict();
        $this->send($this->event(['type' => 'payment.provider_rejected']))->assertConflict();
        $this->assertDatabaseCount('olkoo_pay_test_webhook_events', 1);
    }

    public function test_refuses_unsigned_altered_expired_and_wrong_key_version(): void
    {
        $event = $this->event();
        $this->postJson(self::PATH, $event)->assertUnauthorized();
        $this->send($event, altered: $this->event(['amountMinor' => 2501]))->assertUnauthorized();
        $this->send($event, timestamp: now()->getTimestamp() - 301)->assertUnauthorized();
        $this->send($event, version: 2)->assertUnauthorized();
        $this->assertDatabaseCount('olkoo_pay_test_webhook_events', 0);
    }

    public function test_refuses_signed_wrong_scope_unsupported_state_and_unbound_order(): void
    {
        foreach ([
            ['applicationId' => self::OTHER],
            ['businessId' => self::OTHER],
            ['environment' => 'LIVE'],
            ['type' => 'payment.settled'],
            ['currency' => 'USD'],
        ] as $changes) {
            $this->send($this->event($changes))->assertUnprocessable();
        }
        $this->send($this->event(['amountMinor' => 2501]))->assertNotFound();
        $this->send($this->event(['intentId' => self::OTHER]))->assertNotFound();
        $this->send($this->event(['orderId' => '102']))->assertNotFound();
        DB::table('orders')->where('id', 101)->update(['environment_id' => 16]);
        $this->send($this->event())->assertNotFound();
        DB::table('orders')->where('id', 101)->update(['environment_id' => 15, 'total_amount' => 5000]);
        $this->send($this->event())->assertNotFound();
        DB::table('orders')->where('id', 101)->update(['total_amount' => 2500, 'payment_method' => 'taramoney']);
        $this->send($this->event())->assertNotFound();
        $this->assertDatabaseHas('orders', ['id' => 101, 'status' => 'pending', 'payment_method' => 'taramoney']);
        $this->assertDatabaseCount('olkoo_pay_test_webhook_events', 0);
    }

    public function test_disabled_route_and_short_key_fail_closed(): void
    {
        config(['olkoo-pay-webhook.enabled' => false]);
        $this->send($this->event())->assertNotFound();
        config(['olkoo-pay-webhook.enabled' => true, 'olkoo-pay-webhook.secret_base64' => base64_encode('short')]);
        $this->send($this->event())->assertNotFound();
        $this->assertDatabaseCount('olkoo_pay_test_webhook_events', 0);
    }

    public function test_interoperates_with_the_actual_java_signed_test_envelope(): void
    {
        $fixturePath = getenv('OLKOO_TEST_INTEROP_FIXTURE');
        if ($fixturePath === false) {
            $this->markTestSkipped('Synthetic Java envelope not provided.');
        }
        $fixture = json_decode(file_get_contents($fixturePath), true, 16, JSON_THROW_ON_ERROR);
        $event = json_decode($fixture['body'], true, 16, JSON_THROW_ON_ERROR);
        $headers = $fixture['headers'];
        config([
            'olkoo-pay-webhook.business_id' => $event['businessId'],
            'olkoo-pay-webhook.application_id' => $event['applicationId'],
            'olkoo-pay-webhook.secret_base64' => $fixture['secretBase64'],
        ]);
        DB::table('olkoo_pay_test_intents')->where('intent_id', self::INTENT)->update([
            'intent_id' => $event['intentId'], 'business_id' => $event['businessId'],
            'application_id' => $event['applicationId'],
        ]);
        $server = [
            'CONTENT_TYPE' => $headers['Content-Type'],
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_OLKOO_EVENT_ID' => $headers['Olkoo-Event-Id'],
            'HTTP_OLKOO_EVENT_TIMESTAMP' => $headers['Olkoo-Event-Timestamp'],
            'HTTP_OLKOO_EVENT_KEY_VERSION' => $headers['Olkoo-Event-Key-Version'],
            'HTTP_OLKOO_EVENT_SIGNATURE' => $headers['Olkoo-Event-Signature'],
        ];
        $this->call('POST', self::PATH, [], [], [], $server, $fixture['body'])->assertNoContent();
        $this->call('POST', self::PATH, [], [], [], $server, $fixture['body'])->assertNoContent();
        $this->call('POST', self::PATH, [], [], [], $server, $fixture['body'].' ')->assertUnauthorized();
        $this->assertDatabaseCount('olkoo_pay_test_webhook_events', 1);
        $this->assertDatabaseHas('orders', ['id' => 101, 'status' => 'pending', 'payment_method' => 'olkoo_pay_test']);
    }

    private function event(array $changes = []): array
    {
        return array_replace([
            'id' => self::EVENT, 'type' => 'payment.provider_confirmed', 'schemaVersion' => 1,
            'environment' => 'TEST', 'businessId' => self::BUSINESS, 'applicationId' => self::APP,
            'intentId' => self::INTENT, 'orderId' => '101', 'amountMinor' => 2500,
            'currency' => 'XAF', 'observedAt' => '2026-12-04T15:01:55Z',
        ], $changes);
    }

    private function send(array $event, ?array $altered = null, ?int $timestamp = null, int $version = 1)
    {
        $timestamp ??= now()->getTimestamp();
        $body = json_encode($event, JSON_THROW_ON_ERROR);
        $canonical = "olkoo-pay:merchant-webhook:v1\n{$timestamp}\n{$version}\n{$event['id']}\n".$body;
        $signature = rtrim(strtr(base64_encode(hash_hmac('sha256', $canonical, self::SECRET, true)), '+/', '-_'), '=');

        return $this->call('POST', self::PATH, [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_OLKOO_EVENT_ID' => $event['id'],
            'HTTP_OLKOO_EVENT_TIMESTAMP' => (string) $timestamp,
            'HTTP_OLKOO_EVENT_KEY_VERSION' => (string) $version,
            'HTTP_OLKOO_EVENT_SIGNATURE' => $signature,
        ], $altered === null ? $body : json_encode($altered, JSON_THROW_ON_ERROR));
    }
}
