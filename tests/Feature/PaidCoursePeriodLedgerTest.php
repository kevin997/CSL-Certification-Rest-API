<?php

namespace Tests\Feature;

use App\Events\OrderCompleted;
use App\Listeners\ProcessOrderItems;
use App\Models\Environment;
use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class PaidCoursePeriodLedgerTest extends TestCase
{
    public function test_only_verified_tier_receipts_grant_scoped_time_limited_access(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->assertSame(0, Artisan::call('migrate:fresh', ['--force' => true]));
        $e = Environment::factory()->create();
        $u = User::factory()->create();
        DB::table("environment_user")->insert(["environment_id"=>$e->id,"user_id"=>$u->id,"role"=>"learner"]);
        session(['current_environment_id' => $e->id]);
        $t = DB::table('templates')->insertGetId(['environment_id'=>$e->id,'created_by'=>$u->id,'title'=>'Fixture template']);
        $c = DB::table('courses')->insertGetId(['environment_id'=>$e->id,'template_id'=>$t,'title'=>'Fixture course','created_by'=>$u->id]);
        $p = DB::table('products')->insertGetId(['environment_id'=>$e->id,'created_by'=>$u->id,
            'name'=>'Fixture subscription','slug'=>'fixture-subscription','price'=>1000,'currency'=>'XAF','status'=>'active',
            'is_subscription'=>1,'subscription_interval'=>'monthly','subscription_interval_count'=>1,'trial_days'=>7]);
        DB::table('product_courses')->insert(['product_id'=>$p,'course_id'=>$c]);
        $o = Order::withoutGlobalScopes()->create(['environment_id'=>$e->id,'user_id'=>$u->id,
            'order_number'=>'ORD-SUB-FIXTURE','status'=>'pending','type'=>Order::TYPE_SUBSCRIPTION_PRODUCT,
            'total_amount'=>1000,'currency'=>'XAF']);

        $planId = DB::table('course_product_plans')->insertGetId(['product_id'=>$p,'name'=>'Annual',
            'price'=>1000,'currency'=>'XAF','interval'=>'yearly','interval_count'=>1,'features'=>'[]']);
        DB::table('order_items')->insert(['order_id'=>$o->id,'product_id'=>$p,'quantity'=>1,'price'=>1000,'total'=>1000,
            'is_subscription'=>1,'course_product_plan_id'=>$planId,'course_product_plan_terms'=>json_encode([
                'version'=>1,'product_id'=>$p,'plan_id'=>$planId,'price'=>'1000.00','currency'=>'XAF','interval'=>'yearly','interval_count'=>1])]);
        $handler = new ProcessOrderItems;
        try {
            $handler->handle(new OrderCompleted($o));
            $this->fail('An event cannot stand in for a receipt.');
        } catch (\RuntimeException $evidenceError) {
            $this->assertSame('A matching verified payment is required for a course plan', $evidenceError->getMessage());
        }
        $this->assertDatabaseCount('paid_course_periods', 0);
        $this->assertDatabaseCount('product_subscriptions', 0);
        $receipt = DB::table('transactions')->insertGetId(['order_id'=>$o->id,'environment_id'=>$e->id,
            'transaction_id'=>(string) \Illuminate\Support\Str::uuid(),'status'=>'completed','verified_at'=>now(),
            'paid_at'=>now(),'currency'=>'XAF','amount'=>1000,'total_amount'=>1000,'gateway_transaction_id'=>'test-reference']);
        $handler->handle(new OrderCompleted($o));
        $handler->handle(new OrderCompleted($o->fresh()));
        $this->assertDatabaseCount('paid_course_periods', 1);
        $this->assertDatabaseHas('enrollments', ['user_id'=>$u->id, 'course_id'=>$c, 'subscription_only'=>true]);
        $policy = new \App\Services\Learner\SubscriptionContentGuard;
        $this->assertTrue($policy->protected($e->id, $t, $c));
        $this->assertTrue($policy->allows($u, $e->id, $t, $c));
        $access = new \App\Services\Learner\PaidCoursePeriods;
        $this->assertTrue($access->allowsTemplate($e->id, $u->id, $t));
        $this->assertFalse($access->allowsTemplate($e->id+1, $u->id, $t));
        $this->assertFalse($access->allowsTemplate($e->id, $u->id+1, $t));
        $this->assertFalse($access->allowsTemplate($e->id, $u->id, $t+1));
        $this->travel(2)->months();
        $this->assertTrue($access->allowsTemplate($e->id, $u->id, $t));
        $end = \App\Models\ProductSubscription::firstOrFail()->ends_at;
        // Exercise Laravel's HTTP middleware/response with the real entitlement policy.
        \Illuminate\Support\Facades\Route::get('/__test_paid_course/{id}', fn () => response()->json(['content' => 'fixture']))
            ->middleware(\App\Http\Middleware\GuardSubscriptionContent::class.':course,id');
        $this->actingAs($u);
        $this->travelTo($end->copy()->subSecond());
        $url = '/__test_paid_course/'.$c.'?environment_id='.$e->id;
        $this->getJson($url)->assertOk();
        $deadline = $policy->accessDeadline($u, $e->id, $t, $c);
        $this->assertSame($end->timestamp, $deadline);
        config(['services.bunny_stream.token_auth_key' => 'test-only', 'services.bunny_stream.cdn_hostname' => 'test.invalid']);
        $bunny = app(\App\Services\BunnyStreamService::class);
        $this->assertSame($end->timestamp, $bunny->signedPlaylistUrl('test-video', notAfter: $deadline)['expires']);
        $this->assertSame(now()->timestamp + 14400, $bunny->signedPlaylistUrl('test-video')['expires']);
        $this->travelTo($end);
        try {
            $bunny->signedPlaylistUrl('test-video', notAfter: $deadline);
            $this->fail('An expired period cannot sign playback.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $ex) {
            $this->assertSame(403, $ex->getStatusCode());
        }
        $this->getJson($url)->assertForbidden()->assertJsonPath('code', 'subscription_renewal_required');
        $item = DB::table('order_items')->where('order_id', $o->id)->first();
        $renew = Order::withoutGlobalScopes()->create(['environment_id'=>$e->id,'user_id'=>$u->id,
            'order_number'=>'ORD-PAID-RENEW','status'=>'pending','type'=>Order::TYPE_SUBSCRIPTION_PRODUCT,
            'total_amount'=>1000,'currency'=>'XAF']);
        DB::table('order_items')->insert(['order_id'=>$renew->id,'product_id'=>$p,'quantity'=>1,'price'=>1000,'total'=>1000,
            'is_subscription'=>1,'course_product_plan_id'=>$planId,'course_product_plan_terms'=>$item->course_product_plan_terms]);
        DB::table('transactions')->insert(['order_id'=>$renew->id,'environment_id'=>$e->id,
            'transaction_id'=>(string) \Illuminate\Support\Str::uuid(),'status'=>'completed','verified_at'=>now(),
            'paid_at'=>now(),'currency'=>'XAF','amount'=>1000,'total_amount'=>1000,'gateway_transaction_id'=>'test-renew-reference']);
        $handler->handle(new OrderCompleted($renew));
        $this->getJson($url)->assertOk();
        $this->assertDatabaseCount('enrollments', 1);
        $this->travelTo($end->copy()->addYearsNoOverflow(1));
        $this->assertFalse($access->allowsTemplate($e->id, $u->id, $t));
        $this->assertFalse($policy->allows($u, $e->id, $t, $c));
        DB::table('enrollments')->where('course_id', $c)->update(['subscription_only'=>false]);
        $this->assertTrue($policy->allows($u, $e->id, $t, $c));
        $this->travelBack();
        DB::table('transactions')->where('id', $receipt)->update(['refunded_at'=>now()]);
        $this->assertFalse($access->allowsTemplate($e->id, $u->id, $t));
    }
}
