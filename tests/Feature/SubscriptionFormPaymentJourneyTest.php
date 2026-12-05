<?php

namespace Tests\Feature;

use App\Events\UserCreatedDuringCheckout;
use App\Models\Environment;
use App\Models\Order;
use App\Models\PaymentGatewaySetting;
use App\Models\SalesForm;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Commission\CommissionService;
use App\Services\Learner\PaidCoursePeriods;
use App\Services\PaymentGateways\PaymentGatewayFactory;
use App\Services\PaymentGateways\PaymentGatewayInterface;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class SubscriptionFormPaymentJourneyTest extends TestCase
{
    protected function tearDown(): void
    {
        PaymentGatewayFactory::clearFakes();
        parent::tearDown();
    }

    #[\PHPUnit\Framework\Attributes\TestWith([false, false])]
    #[\PHPUnit\Framework\Attributes\TestWith([true, false])]
    #[\PHPUnit\Framework\Attributes\TestWith([false, true])]
    public function test_checkout_retries_use_one_payment_attempt(bool $loseResponse, bool $classic): void
    {
        config(['subscription-checkout.signed_in_tiers'=>false]);
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->assertSame(0, Artisan::call('migrate:fresh', ['--force' => true]));
        Http::preventStrayRequests();
        Notification::fake();
        Event::fake([UserCreatedDuringCheckout::class]);

        $host = 'subscription-fixture.csl-brands.com';
        $e = Environment::factory()->create(['primary_domain' => $host, 'domain_verified_at' => now(), 'is_active' => true]);
        $u = User::factory()->create();
        $teacher = User::factory()->create();
        DB::table('environment_user')->insert(['environment_id'=>$e->id,'user_id'=>$u->id,'role'=>'learner']);
        $this->withSession(['current_environment_id' => $e->id]);
        Sanctum::actingAs($u);

        $template = DB::table('templates')->insertGetId(['environment_id'=>$e->id,'created_by'=>$teacher->id,'title'=>'Fixture']);
        $course = DB::table('courses')->insertGetId(['environment_id'=>$e->id,'template_id'=>$template,'title'=>'Fixture course','created_by'=>$teacher->id]);
        $block = DB::table('blocks')->insertGetId(['template_id'=>$template,'title'=>'Fixture block','created_by'=>$teacher->id]);
        $activity = DB::table('activities')->insertGetId(['title'=>'Fixture activity','type'=>'text','created_by'=>$teacher->id,'block_id'=>$block]);
        DB::table('text_contents')->insert(['activity_id'=>$activity,'title'=>'Fixture text','format'=>'plain','content'=>'Protected lesson text.','created_by'=>$teacher->id]);

        $product = DB::table('products')->insertGetId(['environment_id'=>$e->id,'created_by'=>$teacher->id,'name'=>'Fixture subscription',
            'slug'=>'fixture-subscription','price'=>2000,'currency'=>'XAF','status'=>'active','is_subscription'=>1,
            'subscription_interval'=>'monthly','subscription_interval_count'=>1]);
        DB::table('product_courses')->insert(['product_id'=>$product,'course_id'=>$course]);
        $plan = DB::table('course_product_plans')->insertGetId(['product_id'=>$product,'name'=>'Annual',
            'price'=>1000,'currency'=>'XAF','interval'=>'yearly','interval_count'=>1,'features'=>'[]','active'=>true]);
        $form = SalesForm::create(['environment_id'=>$e->id,'created_by'=>$teacher->id,'title'=>'Fixture form','slug'=>'fixture-form','status'=>'published']);
        $form->products()->attach($product);

        $gateway = PaymentGatewaySetting::withoutGlobalScopes()->forceCreate(['environment_id'=>$e->id,
            'gateway_name'=>'Fixture Stripe','code'=>'stripe','status'=>true,'is_default'=>true,'mode'=>'live','settings'=>['publishable_key'=>'pk_live_fixture','api_key'=>'sk_live_fixture','webhook_secret'=>'whsec_fixture']]);
        $fake = \Mockery::mock(PaymentGatewayInterface::class);
        $fake->shouldReceive('createPayment')->twice()->withArgs(fn (Transaction $payment, array $ignored) =>
            DB::transactionLevel() === 0 && $payment->currency === 'XAF' && bccomp((string) $payment->total_amount, '1000.00', 2) === 0
        )->andReturn($loseResponse ? ['success'=>false,'message'=>'Synthetic gateway timeout'] : ['success'=>true,'type'=>'client_secret','value'=>'synthetic-payment-reference','publishable_key'=>'synthetic-only']);
        PaymentGatewayFactory::fake('stripe', $fake);

        $commission = \Mockery::mock(CommissionService::class);
        $commission->shouldReceive('calculateTransactionAmountsWithCommissionIncluded')->andReturn([
            'fee_amount'=>0,'tax_zone'=>null,'tax_rate'=>0,'tax_amount'=>0,'total_amount'=>'1000.00',
        ]);
        $this->instance(CommissionService::class, $commission);

        $base = 'https://'.$host.'/api';
        $formFields = ['email'=>$u->email,'name'=>'Fixture Student','answers'=>['fixture'=>'Synthetic answer'], 'subscription_plan_id'=>$plan];
        $this->postJson($base.'/sales-forms/public/fixture-form/submit', $formFields)->assertConflict();
        config(['subscription-checkout.signed_in_tiers'=>true]);
        $intent = null;
        if ($classic) {
            $this->getJson($base.'/storefront/'.$e->id.'/products/'.$product.'/subscription-plans')
                ->assertOk()->assertJsonPath('data.checkout_enabled', true)->assertJsonPath('data.plans.0.id', $plan);
        } else {
            $intent = $this->postJson($base.'/sales-forms/public/fixture-form/submit', $formFields)
                ->assertCreated()->json('data.subscription_intent_id');
            $this->assertIsString($intent);
        }
        $this->assertDatabaseCount('orders', 0);

        $body = ['email'=>$u->email,'name'=>'Fixture Student','products'=>[['id'=>$product,'quantity'=>1,'subscription_plan_id'=>$plan]],
            'payment_method'=>$gateway->id,'billing_address'=>'Fixture address','billing_city'=>'Douala','billing_state'=>'LT','billing_country'=>'CM',
            ...($classic ? [] : ['subscription_intent_id'=>$intent])];
        $checkout = $base.'/subscription-products/'.$e->id.'/subscribe';
        $paid = $this->postJson($checkout, $body);
        if ($loseResponse) {
            $paid->assertConflict()->assertJsonPath('code', 'payment_status_unverified');
        } else {
            $paid->assertOk();
        }
        $orderId = $paid->json($loseResponse ? 'data.order_id' : 'data.order.id');
        $this->postJson($checkout, $body)->assertConflict()->assertJsonPath('data.order_id', $orderId);
        unset($body['subscription_intent_id']);
        $this->postJson($checkout, $body)->assertConflict()->assertJsonPath('data.order_id', $orderId);
        $this->assertDatabaseCount('orders', 1);
        $o = Order::withoutGlobalScopes()->findOrFail($orderId);
        if ($classic) {
            $this->assertDatabaseCount('sales_form_submissions', 0);
        } else {
            $this->assertDatabaseHas('sales_form_submissions', ['id'=>$o->sales_form_submission_id,'sales_form_id'=>$form->id,'status'=>'pending']);
        }
        $this->assertDatabaseHas('order_items', ['order_id'=>$o->id,'course_product_plan_id'=>$plan,'total'=>1000]);
        $this->assertFalse((new PaidCoursePeriods)->allowsTemplate($e->id,$u->id,$template,$course));

        $txn = Transaction::query()->where('order_id', $o->id)->firstOrFail();
        $this->postJson($base.'/subscription-products/orders/'.$o->id.'/continue-payment', [
            'payment_method' => (string) $gateway->id,
        ])->assertConflict()->assertJsonPath('code', 'payment_status_unverified');
        $this->assertDatabaseHas('transactions', ['id'=>$txn->id, 'transaction_id'=>$txn->transaction_id, 'status'=>'pending']);

        $webhook = $base.'/payments/transactions/webhook/stripe/'.$e->id;
        $receipt = ['id'=>'pi_fixture','object'=>'payment_intent','livemode'=>true,'status'=>'succeeded','currency'=>'xaf',
            'metadata'=>['transaction_id'=>(string) $txn->id,'order_id'=>(string) $o->id,'environment_id'=>(string) $e->id]];
        $postReceipt = function (string $eventId, int $amount, ?array $differentReceipt = null) use ($webhook, $receipt) {
            $body = json_encode(['id'=>$eventId,'type'=>'payment_intent.succeeded',
                'data'=>['object'=>($differentReceipt ?? $receipt) + ['amount'=>$amount, 'amount_received'=>$amount]]], JSON_THROW_ON_ERROR);
            $timestamp = time();
            $signature = hash_hmac('sha256', $timestamp.'.'.$body, 'whsec_fixture');

            return $this->call('POST', $webhook, [], [], [], [
                'CONTENT_TYPE'=>'application/json','HTTP_ACCEPT'=>'application/json',
                'HTTP_STRIPE_SIGNATURE'=>'t='.$timestamp.',v1='.$signature,
            ], $body);
        };
        $postReceipt('evt_test_mode', 1000, array_merge($receipt, ['livemode'=>false]))->assertOk()->assertJsonPath('status', 'failed');
        $postReceipt('evt_wrong_amount', 100000)->assertOk()->assertJsonPath('status', 'failed');
        $this->assertFalse((new PaidCoursePeriods)->allowsTemplate($e->id,$u->id,$template,$course));
        $postReceipt('evt_correct_amount', 1000)->assertOk()->assertJsonPath('status', 'processed');
        $postReceipt('evt_correct_amount', 1000)->assertOk()->assertJsonPath('status', 'duplicate');
        $this->assertDatabaseHas('transactions', ['id'=>$txn->id, 'gateway_transaction_id'=>'pi_fixture','status'=>'completed']);
        $this->assertDatabaseCount('paid_course_periods', 1);
        if ($classic) {
            $this->assertDatabaseCount('sales_form_submissions', 0);
        } else {
            $this->assertDatabaseHas('sales_form_submissions', ['id'=>$o->sales_form_submission_id,'status'=>'completed']);
        }
        $this->assertTrue((new PaidCoursePeriods)->allowsTemplate($e->id,$u->id,$template,$course));
        $expires = DB::table('paid_course_periods')->where('course_id',$course)->value('ends_at');
        $this->travelTo(\Illuminate\Support\Carbon::parse($expires));
        $this->assertFalse((new PaidCoursePeriods)->allowsTemplate($e->id,$u->id,$template,$course));
        $period = DB::table('paid_course_periods')->where('course_id',$course)->first();
        $renew = $base.'/subscription-products/subscriptions/'.$period->product_subscription_id.'/renew';
        $renewal = ['payment_method'=>$gateway->id, 'previous_order_item_id'=>$period->order_item_id];
        config(["subscription-checkout.stripe_tier_renewals"=>false]);
        $this->postJson($renew, $renewal)->assertConflict()->assertJsonPath('code', 'subscription_plan_renewal_unavailable');
        config(['subscription-checkout.stripe_tier_renewals'=>true]);
        $summary = $base.'/subscription-products/subscriptions/'.$period->product_subscription_id;
        $this->getJson($summary)->assertOk()->assertJsonPath('data.subscription.tier_renewal.state', 'available')
            ->assertJsonPath('data.subscription.tier_renewal.previous_order_item_id', (int) $period->order_item_id)
            ->assertJsonPath('data.subscription.tier_renewal.price', '1000.00')
            ->assertJsonPath('data.subscription.tier_renewal.currency', 'XAF');

        $started = $this->postJson($renew, $renewal);
        if ($loseResponse) {
            $started->assertConflict()->assertJsonPath('code', 'payment_status_unverified');
        } else {
            $started->assertOk();
        }
        $renewalOrder = $started->json($loseResponse ? 'data.order_id' : 'data.order.id');
        $this->postJson($renew, $renewal)->assertConflict()->assertJsonPath('data.order_id', $renewalOrder);
        $this->getJson($summary)->assertOk()->assertJsonPath('data.subscription.tier_renewal.state', 'pending')
            ->assertJsonPath('data.subscription.tier_renewal.order_id', (string) $renewalOrder);

        $this->assertDatabaseCount('transactions', 2);
        $renewalTransaction = Transaction::where('order_id', $renewalOrder)->firstOrFail();
        $renewalReceipt = $receipt;
        $renewalReceipt['id'] = 'pi_fixture_renew';
        $renewalReceipt['metadata']['transaction_id'] = (string) $renewalTransaction->id;
        $renewalReceipt['metadata']['order_id'] = (string) $renewalOrder;
        $postReceipt('evt_renew_correct', 1000, $renewalReceipt)->assertOk()->assertJsonPath('status', 'processed');
        $postReceipt('evt_renew_replayed', 1000, $renewalReceipt)->assertOk()->assertJsonPath('status', 'skipped');
        $this->assertDatabaseCount('paid_course_periods', 2);
        $this->assertDatabaseCount('product_subscriptions', 1);
        $this->assertTrue((new PaidCoursePeriods)->allowsTemplate($e->id,$u->id,$template,$course));
        $this->travelBack();
    }
}
