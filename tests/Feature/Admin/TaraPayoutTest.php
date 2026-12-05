<?php

namespace Tests\Feature\Admin;

use App\Models\Environment;
use App\Models\PaymentGatewaySetting;
use App\Models\TaraPayout;
use App\Models\TaraPayoutDestination;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TaraPayoutTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['tara-payouts.execution_enabled' => true]);
    }

    private function login(string $role = 'super_admin'): User
    {
        $user = User::factory()->create(['role' => $role]);
        Sanctum::actingAs($user);

        return $user;
    }

    private function gateway(array $settings = []): void
    {
        Environment::factory()->create(['id' => 15]);
        PaymentGatewaySetting::withoutEvents(fn () => PaymentGatewaySetting::withoutGlobalScopes()->forceCreate([
            'environment_id' => 15,
            'gateway_name' => 'TaraMoney',
            'code' => 'taramoney',
            'status' => true,
            'mode' => 'live',
            'settings' => $settings + ['api_key' => 'production-key', 'business_id' => 'bootcamps-business'],
        ]));
    }

    private function destination(string $type = 'mobile_money', string $identifier = '237699123456'): TaraPayoutDestination
    {
        return TaraPayoutDestination::create([
            'name' => 'Recipient',
            'type' => $type,
            'identifier' => $identifier,
            'phone_number' => '237699123456',
            'created_by' => auth()->id(),
        ]);
    }

    private function payload(TaraPayoutDestination $destination): array
    {
        return ['destinationId' => $destination->id, 'amount' => 5000, 'requestId' => (string) Str::uuid()];
    }

    public function test_execution_gate_blocks_without_creating_an_attempt_or_calling_tara(): void
    {
        $this->login();
        $destination = $this->destination();
        config(['tara-payouts.execution_enabled' => false]);
        Http::fake();

        $this->postJson('/api/admin/tara-payouts', $this->payload($destination))->assertServiceUnavailable()
            ->assertJsonPath('data.status', 'unavailable');
        $this->assertDatabaseCount('tara_payouts', 0);
        Http::assertNothingSent();
    }

    public function test_authentication_and_global_role_are_required_for_every_operation(): void
    {
        $this->getJson('/api/admin/tara-payout-destinations')->assertUnauthorized();
        $this->postJson('/api/admin/tara-payout-destinations')->assertUnauthorized();
        $this->postJson('/api/admin/tara-payouts')->assertUnauthorized();
        foreach (['admin', 'individual_teacher', 'sales_agent', 'learner'] as $role) {
            $this->login($role);
            $this->getJson('/api/admin/tara-payout-destinations')->assertForbidden();
            $this->postJson('/api/admin/tara-payout-destinations')->assertForbidden();
            $this->postJson('/api/admin/tara-payouts')->assertForbidden();
        }
        Http::assertNothingSent();
    }

    #[DataProvider('destinationTypes')]
    public function test_destinations_are_saved_encrypted_and_available_to_the_admin(string $type, string $identifier, string $canonical): void
    {
        $this->login();
        $data = ['name' => 'Recipient', 'type' => $type, 'identifier' => $identifier];
        if ($type !== 'mobile_money') {
            $data['phoneNumber'] = '+237 699 123 456';
        }
        $created = $this->postJson('/api/admin/tara-payout-destinations', $data)
            ->assertCreated()->assertJsonPath('data.identifier', $canonical)
            ->assertJsonPath('data.phoneNumber', '237699123456');
        $this->getJson('/api/admin/tara-payout-destinations')->assertOk()
            ->assertJsonPath('data.0.id', $created->json('data.id'))
            ->assertJsonPath('data.0.identifier', $canonical);
        $raw = DB::table('tara_payout_destinations')->first();
        $this->assertNotSame($canonical, $raw->identifier);
        $this->assertNotSame('237699123456', $raw->phone_number);
        $this->assertArrayNotHasKey('environment_id', (array) $raw);
        Http::assertNothingSent();
    }

    public static function destinationTypes(): array
    {
        return [
            ['mobile_money', '+237 699 123 456', '237699123456'],
            ['paypal', 'payee@example.com', 'payee@example.com'],
            ['bank', 'de89 3704 0044 0532 0130 00', 'DE89370400440532013000'],
            ['tara_business', 'tara-business-123', 'tara-business-123'],
        ];
    }

    public function test_invalid_destination_details_and_missing_contact_phone_are_rejected(): void
    {
        $this->login();
        foreach ([
            ['type' => 'mobile_money', 'identifier' => '699123456'],
            ['type' => 'paypal', 'identifier' => 'invalid-email'],
            ['type' => 'bank', 'identifier' => 'DE89370400440532013001'],
            ['type' => 'other', 'identifier' => 'anything'],
        ] as $data) {
            $this->postJson('/api/admin/tara-payout-destinations', $data + ['name' => 'Recipient', 'phoneNumber' => '237699123456'])
                ->assertUnprocessable();
        }
        $this->postJson('/api/admin/tara-payout-destinations', [
            'name' => 'Recipient', 'type' => 'paypal', 'identifier' => 'payee@example.com',
        ])->assertUnprocessable()->assertJsonValidationErrors('phoneNumber');
        $this->assertDatabaseCount('tara_payout_destinations', 0);
    }

    public function test_form_encoded_posts_are_rejected_before_creating_destinations_or_payouts(): void
    {
        $this->login();
        $this->post('/api/admin/tara-payout-destinations', [
            'name' => 'Recipient', 'type' => 'mobile_money', 'identifier' => '237699123456',
        ], ['Accept' => 'application/json'])->assertStatus(415);
        $this->post('/api/admin/tara-payouts', $this->payload($this->destination()), ['Accept' => 'application/json'])
            ->assertStatus(415);
        $this->assertDatabaseCount('tara_payouts', 0);
        Http::assertNothingSent();
    }

    public function test_legacy_double_encoded_gateway_settings_are_supported(): void
    {
        $this->login();
        $this->gateway();
        PaymentGatewaySetting::withoutEvents(fn () => PaymentGatewaySetting::withoutGlobalScopes()->where('environment_id', 15)->first()
            ->update(['settings' => json_encode(['api_key' => 'legacy-key', 'business_id' => 'legacy-business'])]));
        Http::fake(['*' => Http::response(['status' => 'PENDING'])]);
        $this->postJson('/api/admin/tara-payouts', $this->payload($this->destination()))
            ->assertOk()->assertJsonPath('data.status', 'pending');
        Http::assertSent(fn ($request) => $request['apiKey'] === 'legacy-key' && $request['businessId'] === 'legacy-business');
    }

    public function test_mobile_payout_uses_only_bootcamps_live_credentials_and_persists_before_sending(): void
    {
        $this->login();
        $this->gateway(['test_mode' => true, 'test_api_key' => 'sandbox-key', 'test_business_id' => 'sandbox-business']);
        $other = Environment::factory()->create();
        session(['current_environment_id' => $other->id]);
        $payload = $this->payload($this->destination());
        Http::fake(function ($request) use ($payload) {
            $this->assertDatabaseHas('tara_payouts', ['request_id' => $payload['requestId'], 'status' => 'pending']);
            $this->assertSame('https://www.dklo.co/api/tara/mobilemoneypayout', $request->url());
            $this->assertSame([
                'apiKey' => 'production-key', 'businessId' => 'bootcamps-business',
                'amount' => 5000, 'phoneNumber' => '237699123456',
            ], $request->data());
            $this->assertTrue($request->hasHeader('Authorization', 'Bearer production-key'));

            return Http::response(['status' => 'SUCCESS', 'payoutId' => 'payout-1']);
        });
        $response = $this->postJson('/api/admin/tara-payouts', $payload)->assertOk()
            ->assertJsonPath('data.status', 'submitted')->assertJsonPath('data.reference', 'payout-1');
        $this->assertStringNotContainsString('production-key', $response->getContent());
        $this->postJson('/api/admin/tara-payouts', $payload)->assertOk()->assertJsonPath('data.status', 'submitted');
        Http::assertSentCount(1);
        $this->assertDatabaseCount('tara_payouts', 1);
    }

    #[DataProvider('generalPayoutMethods')]
    public function test_other_destinations_use_the_general_payout_contract(string $type, string $identifier, string $method): void
    {
        $this->login();
        $this->gateway();
        Http::fake(['https://www.dklo.co/api/tara/payout/create' => Http::response(['status' => 'SUCCESS'])]);
        $this->postJson('/api/admin/tara-payouts', $this->payload($this->destination($type, $identifier)))
            ->assertOk()->assertJsonPath('data.status', 'submitted');
        Http::assertSent(fn ($request) => $request['paymentMethod'] === $method
            && $request['receiverId'] === $identifier
            && $request['receiverName'] === 'Recipient'
            && $request['receiverPhoneNumber'] === '237699123456');
    }

    public static function generalPayoutMethods(): array
    {
        return [
            ['paypal', 'payee@example.com', 'PAYPAL'],
            ['bank', 'DE89370400440532013000', 'BANK_WIRE_TRANSFER'],
            ['tara_business', 'business-123', 'TARA_BUSINESS'],
        ];
    }

    public function test_a_request_id_cannot_be_reused_for_another_amount_or_operator(): void
    {
        $this->login();
        $this->gateway();
        Http::fake(['*' => Http::response(['status' => 'SUCCESS'])]);
        $payload = $this->payload($this->destination());
        $this->postJson('/api/admin/tara-payouts', $payload)->assertOk();
        $payload['amount'] = 6000;
        $this->postJson('/api/admin/tara-payouts', $payload)->assertConflict();
        $payload['amount'] = 5000;
        $this->login();
        $this->postJson('/api/admin/tara-payouts', $payload)->assertConflict();
        Http::assertSentCount(1);
    }

    public function test_an_inflight_claim_returns_pending_without_sending_again(): void
    {
        $user = $this->login();
        $payload = $this->payload($this->destination());
        TaraPayout::create([
            'request_id' => $payload['requestId'], 'destination_id' => $payload['destinationId'],
            'amount' => $payload['amount'], 'created_by' => $user->id, 'status' => 'pending',
        ]);
        $payload['requestId'] = strtoupper($payload['requestId']);
        $this->postJson('/api/admin/tara-payouts', $payload)->assertOk()->assertJsonPath('data.status', 'pending');
        Http::assertNothingSent();
    }

    public function test_provider_business_failure_is_rejected_without_leaking_its_message(): void
    {
        $this->login();
        $this->gateway();
        Http::fake(['*' => Http::response(['status' => 'FAILURE', 'message' => 'secret production-key'])]);
        $payload = $this->payload($this->destination());
        $response = $this->postJson('/api/admin/tara-payouts', $payload)->assertUnprocessable()->assertJsonPath('data.status', 'failed');
        $this->assertStringNotContainsString('production-key', $response->getContent());
        $this->postJson('/api/admin/tara-payouts', $payload)->assertUnprocessable();
        Http::assertSentCount(1);
    }

    public function test_timeout_is_uncertain_and_is_never_automatically_retried(): void
    {
        $this->login();
        $this->gateway();
        $attempts = 0;
        Http::fake(function () use (&$attempts) {
            $attempts++;
            throw new ConnectionException('timeout with secret production-key');
        });
        $payload = $this->payload($this->destination());
        $this->postJson('/api/admin/tara-payouts', $payload)->assertOk()->assertJsonPath('data.status', 'uncertain');
        $this->postJson('/api/admin/tara-payouts', $payload)->assertOk()->assertJsonPath('data.status', 'uncertain');
        $this->assertSame(1, $attempts);
    }

    #[DataProvider('uncertainResponses')]
    public function test_unknown_and_server_error_responses_remain_uncertain(mixed $body, int $status): void
    {
        $this->login();
        $this->gateway();
        Http::fake(['*' => Http::response($body, $status)]);
        $this->postJson('/api/admin/tara-payouts', $this->payload($this->destination()))
            ->assertOk()->assertJsonPath('data.status', 'uncertain');
    }

    public static function uncertainResponses(): array
    {
        return [[['message' => 'accepted'], 200], ['not json', 200], [['status' => 'SUCCESS'], 503], [['status' => 'FAILURE'], 500], [['status' => 'FAILURE'], 503], [[], 408], [[], 409]];
    }

    public function test_missing_credentials_prevents_a_provider_call(): void
    {
        $this->login();
        $this->postJson('/api/admin/tara-payouts', $this->payload($this->destination()))
            ->assertServiceUnavailable()->assertJsonPath('data.status', 'unavailable');
        Http::assertNothingSent();
    }

    #[DataProvider('unavailableGatewayStates')]
    public function test_inactive_sandbox_and_deleted_bootcamps_gateways_cannot_fund_payouts(array $attributes): void
    {
        $this->login();
        $this->gateway();
        PaymentGatewaySetting::withoutGlobalScopes()->where('environment_id', 15)->update($attributes);
        $this->postJson('/api/admin/tara-payouts', $this->payload($this->destination()))
            ->assertServiceUnavailable()->assertJsonPath('data.status', 'unavailable');
        Http::assertNothingSent();
    }

    public static function unavailableGatewayStates(): array
    {
        return [
            [['status' => false]],
            [['mode' => 'sandbox']],
            [['deleted_at' => '2026-12-01 00:00:00']],
        ];
    }

    public function test_invalid_payout_inputs_are_rejected_before_a_provider_call(): void
    {
        $this->login();
        $payload = $this->payload($this->destination());
        foreach ([0, -1, 1.5, 2147483648] as $amount) {
            $this->postJson('/api/admin/tara-payouts', array_replace($payload, ['amount' => $amount]))
                ->assertUnprocessable()->assertJsonValidationErrors('amount');
        }
        $this->postJson('/api/admin/tara-payouts', array_replace($payload, ['requestId' => 'invalid']))
            ->assertUnprocessable()->assertJsonValidationErrors('requestId');
        $this->postJson('/api/admin/tara-payouts', array_replace($payload, ['destinationId' => 9999]))
            ->assertUnprocessable()->assertJsonValidationErrors('destinationId');
        Http::assertNothingSent();
        $this->assertDatabaseCount('tara_payouts', 0);
    }
}
