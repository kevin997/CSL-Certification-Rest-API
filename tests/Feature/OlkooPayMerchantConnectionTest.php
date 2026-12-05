<?php

namespace Tests\Feature;

use App\Models\Environment;
use App\Models\User;
use App\Payments\Olkoo\LiveCheckout;
use App\Payments\Olkoo\MerchantConnectionBridge;
use App\Payments\Olkoo\MerchantConnectionService;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

final class OlkooPayMerchantConnectionTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'test-merchant-connection-assertion-key-with-enough-bytes';

    public function test_connection_belongs_to_the_initiating_actor_and_its_own_space(): void
    {
        config(['olkoo-pay-live.merchant_connection_enabled' => true,
            'olkoo-pay-live.merchant_connection_assertion_secret' => self::KEY, 'olkoo-pay-live.linked_spaces' => true]);
        $actor = User::factory()->create();
        $differentActor = User::factory()->create();
        $space = Environment::factory()->create([
            'owner_id' => $actor->id, 'primary_domain' => 'formation-one.getkursa.space', 'domain_verified_at' => now(),
        ]);
        $another = Environment::factory()->create([
            'owner_id' => $differentActor->id, 'primary_domain' => 'formation-two.getkursa.space', 'domain_verified_at' => now(),
        ]);
        $bridge = Mockery::mock(MerchantConnectionBridge::class);
        $bridge->shouldReceive('transportReady')->andReturnTrue();
        $this->instance(MerchantConnectionBridge::class, $bridge);
        $service = app(MerchantConnectionService::class);

        $target = parse_url($service->begin($space, (string) $actor->id));
        $this->assertSame('pay.olkoo.com', $target['host']);
        $this->assertArrayNotHasKey('query', $target);
        parse_str($target['fragment'], $signed);
        $claims = JWT::decode($signed['request'], new Key(self::KEY, 'HS256'));
        $state = $claims->jti;
        $this->assertSame("kursa:live:space:{$space->id}", $claims->sub);
        $this->assertSame('https://formation-one.getkursa.space', $claims->origin);
        $code = str_repeat('a', 43);
        $this->assertFalse($service->exchange((int) $space->id, (string) $differentActor->id, $state, $code));
        $this->assertFalse($service->exchange((int) $another->id, (string) $actor->id, $state, $code));

        $business = (string) Str::uuid();
        $application = (string) Str::uuid();
        $bridge->shouldReceive('exchangeConnection')->once()->withArgs(function ($assertion, $actualCode, $verifier) use ($claims, $code) {
            $proof = JWT::decode($assertion, new Key(self::KEY, 'HS256'));
            $expectedChallenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

            return $proof->sub === $claims->sub && $proof->jti === $claims->jti
                && $proof->code_hash === hash('sha256', $code) && $actualCode === $code
                && $expectedChallenge === $claims->challenge;
        })->andReturn(['channel' => (string) Str::uuid(), 'business' => $business,
            'app' => $application, 'state' => 'connected', 'checkout_ready' => false]);

        $this->assertTrue($service->exchange((int) $space->id, (string) $actor->id, $state, $code));
        $this->assertTrue($service->exchange((int) $space->id, (string) $actor->id, $state, $code));
        $this->assertSame(['business' => $business, 'app' => $application], LiveCheckout::binding((int) $space->id));
        $this->assertNull(LiveCheckout::binding((int) $another->id));
        $this->assertFalse((bool) $service->connection((int) $space->id)->checkout_ready);
        $this->assertDatabaseCount('olkoo_merchant_connections', 1);
        $this->assertDatabaseHas('olkoo_merchant_connection_requests', ['state' => $state, 'encrypted_verifier' => '']);
    }
}
