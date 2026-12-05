<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\CourseProductPlanController;
use App\Http\Middleware\EnsureAcademyStaff;
use App\Models\CourseProductPlan;
use App\Models\Environment;
use App\Models\Order;
use App\Models\SalesForm;
use App\Models\User;
use App\Services\Subscriptions\PlanCheckoutGate;
use App\Services\Learner\SubscriptionContentGuard;
use App\Services\Subscriptions\SalesFormTierIntent;
use App\Services\Subscriptions\SubscriptionTierQuote;
use App\Support\Tenancy\EnvironmentContext;
use App\Support\Tenancy\EnvironmentResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;

final class CourseProductPlansTest extends TestCase
{
    public function test_only_active_plans_are_public_and_unavailable_to_legacy_checkout(): void
    {
        config(['subscription-checkout.signed_in_tiers'=>false]);
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->assertSame(0, Artisan::call('migrate:fresh', ['--force' => true]));
        $space = Environment::factory()->create(['domain_verified_at' => now()]);
        $user = User::factory()->create();
        session(['current_environment_id' => $space->id]);
        $p = DB::table('products')->insertGetId(['environment_id' => $space->id, 'created_by' => $user->id, 'name' => 'Class',
            'slug' => 'class', 'price' => 14, 'currency' => 'USD', 'status' => 'active', 'is_subscription' => true]);
        $template = DB::table('templates')->insertGetId(['environment_id'=>$space->id,'created_by'=>$user->id,'title'=>'Draft plan fixture']);
        $course = DB::table('courses')->insertGetId(['environment_id'=>$space->id,'template_id'=>$template,'created_by'=>$user->id,'title'=>'Fixture course']);
        DB::table('product_courses')->insert(['product_id'=>$p,'course_id'=>$course]);
        $guard = app(SubscriptionContentGuard::class);
        $data = ['name' => 'Pro', 'price' => '10.50', 'currency' => 'USD', 'features' => ['Coaching'], 'recommended' => true, 'interval' => 'monthly', 'interval_count' => 1, 'active' => true];
        $r = Request::create('/', 'POST', $data);
        $r->setUserResolver(fn () => $user);
        $r->attributes->set(EnsureAcademyStaff::ACADEMY_ID, $space->id);
        $r->attributes->set(EnvironmentResolver::REQUEST_ATTRIBUTE, new EnvironmentContext($space, 'host', $space->primary_domain));
        $controller = new CourseProductPlanController;
        $this->assertNull(PlanCheckoutGate::previewOnly($r, $space->id, [$p]));
        $created = $controller->save($r, $p)->getData(true)['data'];
        $this->assertSame('10.50', $created['price']);
        $this->assertSame(['Coaching'], $created['features']);
        $this->assertFalse($created['active']);
        $this->assertFalse($controller->catalog($r, $space->id, $p)->getData(true)['data']['requires_plan']);
        $this->assertFalse($guard->protected($space->id, $template, $course));
        $this->assertSame([], $controller->catalog($r, $space->id, $p)->getData(true)['data']['plans']);
        $this->assertSame($created['id'], $controller->index($r, $p)->getData(true)['data']['plans'][0]['id']);
        $this->assertNull(PlanCheckoutGate::previewOnly($r, $space->id, [$p]));
        $r->merge(['subscription_plan_id' => $created['id']]);
        $this->assertSame(409, PlanCheckoutGate::previewOnly($r, $space->id, [$p])->getStatusCode());
        $r->request->remove('subscription_plan_id');
        // Simulate a future live activation only inside this disposable fixture.
        config(['subscription-checkout.signed_in_tiers' => true]);
        try {
            $controller->save($r, $p, $created['id']);
            $this->fail('Missing gateway and unsupported course cannot publish.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
        }
        $block = DB::table('blocks')->insertGetId(['template_id'=>$template,'title'=>'Fixture block','created_by'=>$user->id]);
        $activity = DB::table('activities')->insertGetId(['title'=>'Fixture','type'=>'text','created_by'=>$user->id,'block_id'=>$block]);
        DB::table('text_contents')->insert(['activity_id'=>$activity,'title'=>'Fixture','format'=>'plain','content'=>'Lesson','created_by'=>$user->id]);
        \App\Models\PaymentGatewaySetting::withoutGlobalScopes()->forceCreate(['environment_id'=>$space->id,
            'gateway_name'=>'Stripe','code'=>'stripe','status'=>true,'mode'=>'live','settings'=>[
                'api_key'=>'sk_live_fixture','publishable_key'=>'pk_live_fixture','webhook_secret'=>'whsec_fixture']]);
        $controller->save($r, $p, $created['id']);
        $this->assertTrue($controller->catalog($r, $space->id, $p)->getData(true)['data']['checkout_enabled']);
        config(['subscription-checkout.signed_in_tiers' => false]);
        $this->assertSame(409, PlanCheckoutGate::previewOnly($r, $space->id, [$p])->getStatusCode());
        $catalog = $controller->catalog($r, $space->id, $p)->getData(true)['data'];
        $this->assertFalse($catalog['checkout_enabled']);
        $this->assertSame($created['id'], $catalog['plans'][0]['id']);
        $this->assertTrue($guard->protected($space->id, $template, $course));
        $terms = CourseProductPlan::findOrFail($created['id'])->termsSnapshot();
        $this->assertSame('10.50', $terms['price']);
        $this->assertSame($p, $terms['product_id']);
        $this->assertSame($created['id'], $terms['plan_id']);
        $learner = User::factory()->create();
        $quote = app(SubscriptionTierQuote::class);
        $this->assertSame($terms, DB::transaction(fn () => $quote->forPurchase($space->id, $p, $created['id'], $learner->id)));
        $this->assertFalse(config('subscription-checkout.signed_in_tiers'));

        $form = SalesForm::create(['environment_id' => $space->id, 'created_by' => $user->id,
            'title' => 'Fixture form', 'slug' => 'fixture-form', 'status' => 'published']);
        $form->products()->attach($p);
        $intents = app(SalesFormTierIntent::class);
        $intentId = $intents->issue($space->id, $learner->id, $form->slug, $p, $created['id']);
        $intent = DB::transaction(fn () => $intents->lockForCheckout($intentId, $space->id, $learner->id));
        $this->assertSame($form->id, $intent->sales_form_id);
        $this->assertSame($terms, json_decode($intent->terms, true));
        try {
            DB::transaction(fn () => $intents->lockForCheckout($intentId, $space->id, $user->id));
            $this->fail('Another learner must not be able to access the checkout intent.');
        } catch (NotFoundHttpException) {
            $this->assertTrue(true);
        }

        $this->assertDatabaseCount('orders', 0);
        DB::transaction(function () use ($intents, $space, $learner, $intentId, $form, $p, $created) {
            $locked = $intents->lockForCheckout($intentId, $space->id, $learner->id);
            $order = Order::withoutGlobalScopes()->create([
                'environment_id' => $space->id, 'user_id' => $learner->id, 'order_number' => 'ORD-SYNTHETIC-FORM',
                'status' => 'pending', 'type' => Order::TYPE_SUBSCRIPTION_PRODUCT, 'total_amount' => '10.50',
                'currency' => 'USD', 'billing_email' => $learner->email, 'billing_name' => $learner->name,
            ]);
            $intents->consumeForOrder($locked, $order);
            DB::table('order_items')->insert(['order_id' => $order->id, 'product_id' => $p, 'quantity' => 1,
                'price' => '10.50', 'total' => '10.50', 'course_product_plan_id' => $created['id']]);
            $this->assertDatabaseHas('sales_form_submissions', ['sales_form_id' => $form->id, 'id' => $order->sales_form_submission_id]);
            $this->assertDatabaseHas('sales_form_tier_intents', ['id' => $intentId, 'order_id' => $order->id, 'encrypted_answers' => null]);
        });
        try {
            DB::transaction(fn () => $intents->lockForCheckout($intentId, $space->id, $learner->id));
            $this->fail('The continuation must be single use.');
        } catch (NotFoundHttpException) {
            $this->assertDatabaseCount('orders', 1);
        }

        $expired = $intents->issue($space->id, $learner->id, $form->slug, $p, $created['id'], ['fixture' => 'pending']);
        DB::table('sales_form_tier_intents')->where('id', $expired)->update(['expires_at' => now()->subMinute()]);
        $this->assertSame(1, $intents->pruneExpired());
        $this->assertDatabaseMissing('sales_form_tier_intents', ['id' => $expired]);
        $this->assertDatabaseHas('sales_form_tier_intents', ['id' => $intentId]);

        $r->merge(['active' => false]);
        $controller->save($r, $p, $created['id']);
        $this->assertSame([], $controller->catalog($r, $space->id, $p)->getData(true)['data']['plans']);
        $this->assertTrue($controller->catalog($r, $space->id, $p)->getData(true)['data']['requires_plan']);
        $this->assertTrue($guard->protected($space->id, $template, $course));
        $this->assertSame(409, PlanCheckoutGate::previewOnly($r, $space->id, [$p])->getStatusCode());
        $this->expectException(NotFoundHttpException::class);
        $controller->catalog($r, $space->id + 100, $p);
    }
}
