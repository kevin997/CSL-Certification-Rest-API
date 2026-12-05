<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Sales\SalesFormController;
use App\Http\Middleware\EnsureAcademyStaff;
use App\Models\Environment;
use App\Models\Order;
use App\Models\PaymentGatewaySetting;
use App\Models\Product;
use App\Models\SalesForm;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Commission\CommissionService;
use App\Services\PaymentGateways\FlutterwaveSpaceCheckout;
use App\Services\PaymentService;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

final class FlutterwaveSpaceCheckoutTest extends TestCase
{
    public function test_public_storefront_and_sales_form_guest_checkout_reach_hosted_payment(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        config(['app.url' => 'https://api-fixture.example.org']);
        $this->assertSame(0, Artisan::call('migrate:fresh', ['--force' => true]));
        Mail::fake();
        Notification::fake();
        Queue::fake();
        $owner = User::factory()->create();
        $space = Environment::factory()->create(['owner_id' => $owner->id, 'primary_domain' => 'space-checkout.csl-brands.com', 'domain_verified_at' => now(), 'is_active' => true, 'is_demo' => false]);
        $gateway = PaymentGatewaySetting::withoutGlobalScopes()->forceCreate(['environment_id' => $space->id, 'gateway_name' => 'flutterwave', 'code' => 'flutterwave', 'display_name' => 'Flutterwave', 'mode' => 'live', 'status' => true, 'settings' => ['secret_key' => Crypt::encryptString('FLWSECK-fixture'), 'webhook_secret' => Crypt::encryptString('fixture-signing-secret')]]);
        $this->withSession(['current_environment_id' => $space->id]);
        $product = Product::create(['name' => 'XAF course', 'slug' => 'local-pricing', 'price' => 1500, 'currency' => 'XAF', 'status' => 'active', 'environment_id' => $space->id, 'created_by' => $owner->id]);
        $form = SalesForm::create(['environment_id' => $space->id, 'created_by' => $owner->id, 'title' => 'XAF enrollment', 'slug' => 'local-form', 'status' => 'published', 'settings' => ['payment_gateway_code' => 'flutterwave']]);
        $form->products()->attach($product->id);
        $base = 'https://'.$space->primary_domain;
        $usd = Product::create(['name' => 'USD course', 'slug' => 'usd-price', 'price' => 15, 'currency' => 'USD', 'status' => 'active', 'environment_id' => $space->id, 'created_by' => $owner->id]);
        $usdForm = SalesForm::create(['environment_id' => $space->id, 'created_by' => $owner->id, 'title' => 'USD enrollment', 'slug' => 'usd-form', 'status' => 'published', 'settings' => ['payment_gateway_code' => 'flutterwave']]);
        $usdForm->products()->attach($usd->id);
        $settingsValidator = new \ReflectionMethod(SalesFormController::class, 'validator');
        foreach ([[[], true], [[$usd->id], true], [[$usd->id, $product->id], true], [[$product->id], false]] as [$ids, $shouldFail]) {
            $settingsRequest = \Illuminate\Http\Request::create('/', 'POST', [
                'title' => 'Fixture', 'settings' => ['payment_gateway_code' => 'flutterwave'], 'product_ids' => $ids,
            ]);
            $settingsRequest->attributes->set(EnsureAcademyStaff::ACADEMY_ID, $space->id);
            $validator = $settingsValidator->invoke(app(SalesFormController::class), $settingsRequest);
            $this->assertSame($shouldFail, $validator->fails());
            $this->assertSame($shouldFail, $validator->errors()->has('settings.payment_gateway_code'));
        }
        $posts = 0;
        Http::preventStrayRequests();
        Http::fake(function (Request $r) use (&$posts) {
            $this->assertSame('https://api.flutterwave.com/v3/payments', $r->url());
            $posts++;
            $this->assertSame(0, DB::transactionLevel());

            return Http::response(['status' => 'success', 'data' => ['link' => 'https://checkout.flutterwave.com/v3/hosted/pay/fixture']]);
        });
        $selector = $base.'/api/storefront/'.$space->id;
        foreach (['payment-gateways', 'payment-methods'] as $endpoint) {
            $this->getJson("$selector/$endpoint")->assertOk()->assertJsonCount(0, 'data');
            $this->getJson("$selector/$endpoint?currency=USD")->assertOk()->assertJsonCount(0, 'data');
            $this->getJson("$selector/$endpoint?currency=XAF")->assertOk()->assertJsonPath('data.0.id', $gateway->id);
        }
        $this->getJson("$selector/payment-gateways?currency=XAF")->assertJsonPath('data.0.supported_currencies', ['XAF']);
        $shopPayload = [
            'name' => 'Learner', 'email' => 'shop@example.org', 'billing_address' => '1 Street', 'billing_city' => 'Douala', 'billing_state' => 'Littoral', 'billing_country' => 'CM',
            'products' => [['id' => $product->id, 'quantity' => 1]], 'payment_method' => (string) $gateway->id,
        ];
        $usdLine = ['id' => $usd->id, 'quantity' => 1];
        foreach ([[$usdLine], [...$shopPayload['products'], $usdLine]] as $cart) {
            $this->postJson("$selector/checkout", array_replace($shopPayload, ['products' => $cart]))
                ->assertUnprocessable()->assertJsonPath('code', 'payment_gateway_currency_unsupported');
        }
        $usdRegistration = ['name' => 'Learner', 'email' => 'usd-form@example.org', 'answers' => ['city' => 'Douala']];
        $this->postJson($base.'/api/sales-forms/public/'.$usdForm->slug.'/submit', $usdRegistration)
            ->assertUnprocessable()->assertJsonPath('code', 'payment_gateway_currency_unsupported');
        $this->assertDatabaseCount('orders', 0);
        $this->assertSame(0, $posts);
        $usdForm->update(['settings' => []]);
        $usdOrder = $this->postJson($base.'/api/sales-forms/public/'.$usdForm->slug.'/submit', $usdRegistration)->assertCreated();
        $this->postJson($base.'/api/sales-forms/orders/'.$usdOrder->json('orders.0.order_id').'/continue-payment',
            ['payment_method' => 'flutterwave', 'checkout_token' => $usdOrder->json('orders.0.checkout_token')])
            ->assertUnprocessable()->assertJsonPath('code', 'payment_gateway_currency_unsupported');
        $this->assertSame(0, $posts);
        $this->assertDatabaseCount('transactions', 0);
        $shop = $this->postJson("$selector/checkout", $shopPayload);
        $this->assertTrue($shop->isSuccessful(), $shop->getContent());
        $shop->assertJsonPath('data.redirect_url', 'https://checkout.flutterwave.com/v3/hosted/pay/fixture');
        $submitted = $this->postJson($base.'/api/sales-forms/public/'.$form->slug.'/submit', ['name' => 'Learner', 'email' => 'form@example.org', 'answers' => ['city' => 'Douala']]);
        $this->assertTrue($submitted->isSuccessful(), $submitted->getContent());
        $payload = ['payment_method' => 'flutterwave', 'checkout_token' => $submitted->json('orders.0.checkout_token')];
        $url = $base.'/api/sales-forms/orders/'.$submitted->json('orders.0.order_id').'/continue-payment';
        $continued = $this->postJson($url, $payload);
        $this->assertTrue($continued->isSuccessful(), $continued->getContent());
        $continued->assertJsonPath('data.redirect_url', 'https://checkout.flutterwave.com/v3/hosted/pay/fixture');
        $this->postJson($url, $payload)->assertOk();
        $this->assertSame(2, $posts);
        $this->assertDatabaseCount('transactions', 2);
        $first = Transaction::withoutGlobalScopes()->where('order_id', $shop->json('data.order_id'))->firstOrFail();
        $other = Transaction::withoutGlobalScopes()->where('order_id', $submitted->json('orders.0.order_id'))->firstOrFail();
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(function (Request $r) use ($first) {
            $this->assertSame('GET', $r->method());
            $ref = $r['tx_ref'];

            return Http::response(['status' => 'success', 'data' => ['id' => 456, 'tx_ref' => $ref, 'status' => 'successful', 'currency' => 'XAF', 'amount' => $ref === $first->gateway_transaction_id ? 1500 : 1499]]);
        });
        $this->assertSame(0, Artisan::call('payments:verify-pending'));
        $this->assertSame('completed', $first->fresh()->status);
        $this->assertSame('pending', $other->fresh()->status);
    }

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
        $failed = json_encode(['event' => 'charge.completed', 'data' => ['id' => 123, 'tx_ref' => $ref, 'status' => 'failed']], JSON_THROW_ON_ERROR);
        $post($space->id, $failed)->assertOk()->assertJsonPath('status', 'ignored');
        $this->assertSame('pending', DB::table('transactions')->where('gateway_transaction_id', $ref)->value('status'));
        $post($space->id, $body)->assertServiceUnavailable();
        $post($space->id, $body)->assertOk()->assertJsonPath('status', 'processed');
        $post($space->id, $body)->assertOk()->assertJsonPath('status', 'duplicate');
        $this->assertSame(2, $gets);
    }
}
