<?php

namespace Tests\Feature;

use App\Models\Environment;
use App\Models\Order;
use App\Models\PaymentGatewaySetting;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Commission\CommissionService;
use App\Services\PaymentGateways\FlutterwaveSpaceCheckout;
use App\Services\PaymentService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

final class FlutterwaveSpaceCheckoutTest extends TestCase
{
    public function test_space_settings_checkout_retry_and_authoritative_receipt(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        config(['app.url' => 'https://api-fixture.example.org']);
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->assertSame(0, Artisan::call('migrate:fresh', ['--force' => true]));
        $owner = User::factory()->create();
        $buyer = User::factory()->create();
        $space = Environment::factory()->create(['owner_id' => $owner->id, 'primary_domain' => 'flw-fixture.csl-brands.com', 'domain_verified_at' => now(), 'is_active' => true, 'is_demo' => false]);
        $other = Environment::factory()->create(['primary_domain' => 'other-fixture.csl-brands.com', 'domain_verified_at' => now(), 'is_active' => true]);
        DB::table('environment_user')->insert([
            ['environment_id' => $space->id, 'user_id' => $owner->id, 'role' => 'instructor'],
            ['environment_id' => $space->id, 'user_id' => $buyer->id, 'role' => 'learner'],
        ]);
        $this->withSession(['current_environment_id' => $space->id]);
        $url = 'https://'.$space->primary_domain;
        $fields = ['environment_id' => $space->id, 'name' => 'MTN / Orange', 'gateway_name' => 'flutterwave', 'code' => 'flutterwave', 'mode' => 'live', 'status' => true,
            'settings' => ['secret_key' => 'FLWSECK-synthetic-fixture', 'webhook_secret' => 'fixture-signing-secret']];
        Sanctum::actingAs($buyer);
        $this->postJson($url.'/api/payment-gateways', $fields)->assertForbidden();
        Sanctum::actingAs($owner);
        $created = $this->postJson($url.'/api/payment-gateways', $fields);
        $created->assertCreated()->assertJsonPath('data.code', 'flutterwave');
        $this->assertStringNotContainsString('fixture-signing-secret', $created->getContent());
        $id = $created->json('data.id');
        $gateway = PaymentGatewaySetting::withoutGlobalScopes()->findOrFail($id);
        $this->assertSame('fixture-signing-secret', Crypt::decryptString($gateway->getSetting('webhook_secret')));
        $this->assertFalse($gateway->is_default);
        $this->putJson($url.'/api/payment-gateways/'.$id, ['settings' => ['secret_key' => '••••••••abcd']])->assertOk();
        $this->assertSame($gateway->getSetting('secret_key'), $gateway->refresh()->getSetting('secret_key'));
        $order = Order::withoutGlobalScopes()->forceCreate(['environment_id' => $space->id, 'user_id' => $buyer->id, 'order_number' => 'FLW-TEST', 'status' => 'pending', 'type' => Order::TYPE_STOREFRONT, 'total_amount' => '1500', 'currency' => 'XAF', 'billing_email' => 'learner@example.org']);
        $comm = Mockery::mock(CommissionService::class);
        $comm->shouldReceive('calculateTransactionAmountsWithCommissionIncluded')->andReturn(['total_amount' => 1500, 'fee_amount' => 0, 'tax_amount' => 0, 'tax_rate' => 0, 'tax_zone' => null]);
        $this->instance(CommissionService::class, $comm);
        $posts = $gets = 0;
        $ref = null;
        Http::preventStrayRequests();
        Http::fake(function (Request $r) use (&$posts, &$gets, &$ref) {
            $this->assertTrue($r->hasHeader('Authorization', 'Bearer FLWSECK-synthetic-fixture'));
            if ($r->method() === 'POST') {
                $posts++;
                $ref = $r['tx_ref'];
                $this->assertSame(0, DB::transactionLevel());
                $this->assertTrue(DB::table('transactions')->where('gateway_transaction_id', $ref)->exists());

                return Http::response(['status' => 'success', 'data' => ['link' => 'https://checkout.flutterwave.com/v3/hosted/pay/fixture']]);
            }
            $gets++;

            return Http::response(['status' => 'success', 'data' => ['status' => 'successful', 'tx_ref' => $ref, 'currency' => 'XAF', 'id' => 123, 'amount' => $gets === 1 ? 1499 : 1500]]);
        });
        $svc = app(FlutterwaveSpaceCheckout::class);
        $initial = app(PaymentService::class)->createPayment((string) $order->id, 'flutterwave');
        $this->assertTrue($initial['success'] ?? false, json_encode($initial));
        $again = $svc->start($space->id, $order->id);
        $this->assertSame($initial['redirect_url'], $again['redirect_url']);
        $this->assertSame(1, $posts);
        $settler = Mockery::mock(PaymentService::class);
        $settler->shouldReceive('applySettlement')->once()->andReturnUsing(fn (Transaction $txn) => DB::table('transactions')->where('id', $txn->id)->update(['status' => 'completed']));
        $this->instance(PaymentService::class, $settler);
        $body = json_encode(['event' => 'charge.completed', 'data' => ['tx_ref' => $ref, 'id' => 123]], JSON_THROW_ON_ERROR);
        $sig = 'fixture-signing-secret';
        $post = fn ($env, $raw, $hash = null) => $this->call('POST', $url.'/api/webhooks/flutterwave/'.$env, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_VERIF_HASH' => $hash ?? $sig], $raw);
        $post($other->id, $body)->assertNotFound();
        $post($space->id, $body, 'invalid-credential')->assertUnauthorized();
        $post($space->id, $body)->assertServiceUnavailable();
        $post($space->id, $body)->assertOk()->assertJsonPath('status', 'processed');
        $post($space->id,$body)->assertOk()->assertJsonPath('status','duplicate');
        $this->assertSame(2,$gets);
    }
}
