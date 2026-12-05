<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\Sales\SalesFormController;
use App\Http\Middleware\EnsureAcademyStaff;
use App\Models\Environment;
use App\Models\PaymentGatewaySetting;
use App\Models\Product;
use App\Models\SalesForm;
use App\Models\Transaction;
use App\Models\User;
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
use Tests\TestCase;

final class CamPaySpaceCheckoutTest extends TestCase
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
        $gateway = PaymentGatewaySetting::withoutGlobalScopes()->forceCreate(['environment_id' => $space->id, 'gateway_name' => 'campay', 'code' => 'campay', 'display_name' => 'CamPay', 'mode' => 'live', 'status' => true, 'settings' => ['access_token' => Crypt::encryptString('FLWSECK-fixture'), 'webhook_secret' => Crypt::encryptString('fixture-signing-secret')]]);
        $this->withSession(['current_environment_id' => $space->id]);
        $product = Product::create(['name' => 'XAF course', 'slug' => 'local-pricing', 'price' => 1500, 'currency' => 'XAF', 'status' => 'active', 'environment_id' => $space->id, 'created_by' => $owner->id]);
        $form = SalesForm::create(['environment_id' => $space->id, 'created_by' => $owner->id, 'title' => 'XAF enrollment', 'slug' => 'local-form', 'status' => 'published']);
        $form->products()->attach($product->id);
        $base = 'https://'.$space->primary_domain;
        $usd = Product::create(['name' => 'USD course', 'slug' => 'usd-price', 'price' => 15, 'currency' => 'USD', 'status' => 'active', 'environment_id' => $space->id, 'created_by' => $owner->id]);
        $usdForm = SalesForm::create(['environment_id' => $space->id, 'created_by' => $owner->id, 'title' => 'USD enrollment', 'slug' => 'usd-form', 'status' => 'published', 'settings' => ['payment_gateway_code' => 'campay']]);
        $usdForm->products()->attach($usd->id);
        $settingsValidator = new \ReflectionMethod(SalesFormController::class, 'validator');
        foreach ([[[], true], [[$usd->id], true], [[$usd->id, $product->id], true], [[$product->id], false]] as [$ids, $shouldFail]) {
            $settingsRequest = \Illuminate\Http\Request::create('/', 'POST', [
                'title' => 'Fixture', 'settings' => ['payment_gateway_code' => 'campay'], 'product_ids' => $ids,
            ]);
            $settingsRequest->attributes->set(EnsureAcademyStaff::ACADEMY_ID, $space->id);
            $validator = $settingsValidator->invoke(app(SalesFormController::class), $settingsRequest);
            $this->assertSame($shouldFail, $validator->fails());
            $this->assertSame($shouldFail, $validator->errors()->has('settings.payment_gateway_code'));
        }
        $posts = 0;
        Http::preventStrayRequests();
        Http::fake(function (Request $r) use (&$posts) {
            $this->assertSame('https://www.campay.net/api/get_payment_link/', $r->url());
            $posts++;
            $this->assertSame(0, DB::transactionLevel());

            return Http::response(['reference' => sprintf('12345678-1234-4234-a234-%012d', $posts), 'link' => 'https://www.campay.net/pay/fixture']);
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
            ['payment_method' => 'campay', 'checkout_token' => $usdOrder->json('orders.0.checkout_token')])
            ->assertUnprocessable()->assertJsonPath('code', 'payment_gateway_currency_unsupported');
        $this->assertSame(0, $posts);
        $this->assertDatabaseCount('transactions', 0);
        $shop = $this->postJson("$selector/checkout", $shopPayload);
        $this->assertTrue($shop->isSuccessful(), $shop->getContent());
        $shop->assertJsonPath('data.redirect_url', 'https://www.campay.net/pay/fixture');
        $submitted = $this->postJson($base.'/api/sales-forms/public/'.$form->slug.'/submit', ['name' => 'Learner', 'email' => 'form@example.org', 'answers' => ['city' => 'Douala']]);
        $this->assertTrue($submitted->isSuccessful(), $submitted->getContent());
        $payload = ['payment_method' => 'campay', 'checkout_token' => $submitted->json('orders.0.checkout_token')];
        $url = $base.'/api/sales-forms/orders/'.$submitted->json('orders.0.order_id').'/continue-payment';
        $continued = $this->postJson($url, $payload);
        $this->assertTrue($continued->isSuccessful(), $continued->getContent());
        $continued->assertJsonPath('data.redirect_url', 'https://www.campay.net/pay/fixture');
        $this->postJson($url, $payload)->assertOk();
        $this->assertSame(2, $posts);
        $this->assertDatabaseCount('transactions', 2);
        $first = Transaction::withoutGlobalScopes()->where('order_id', $shop->json('data.order_id'))->firstOrFail();
        $other = Transaction::withoutGlobalScopes()->where('order_id', $submitted->json('orders.0.order_id'))->firstOrFail();
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(function (Request $r) use ($first) {
            $this->assertSame('GET', $r->method());
            $ref = basename(rtrim($r->url(), '/'));
            $txn = Transaction::withoutGlobalScopes()->where('gateway_transaction_id', $ref)->firstOrFail();

            return Http::response(['reference' => $ref, 'external_reference' => $txn->transaction_id, 'currency' => 'XAF', 'amount' => $txn->id === $first->id ? 1500 : 1499, 'status' => 'SUCCESSFUL']);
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
        $fields = ['environment_id' => $space->id, 'name' => 'MTN / Orange', 'gateway_name' => 'campay', 'code' => 'campay', 'mode' => 'live', 'status' => true,
            'settings' => ['access_token' => 'FLWSECK-synthetic-fixture', 'webhook_secret' => 'fixture-signing-secret']];
        Sanctum::actingAs($buyer);
        $this->postJson($url.'/api/payment-gateways', $fields)->assertForbidden();
        Sanctum::actingAs($owner);
        $created = $this->postJson($url.'/api/payment-gateways', $fields);
        $created->assertCreated()->assertJsonPath('data.code', 'campay');
        $this->assertStringNotContainsString('fixture-signing-secret', $created->getContent());
        $id = $created->json('data.id');
        $gateway = PaymentGatewaySetting::withoutGlobalScopes()->findOrFail($id);
        $this->assertSame('fixture-signing-secret', Crypt::decryptString($gateway->getSetting('webhook_secret')));
        $this->assertFalse($gateway->is_default);
        $this->putJson($url.'/api/payment-gateways/'.$id, ['settings' => ['access_token' => '••••••••abcd']])->assertOk();
        $this->assertSame($gateway->getSetting('access_token'), $gateway->refresh()->getSetting('access_token'));
    }
}
