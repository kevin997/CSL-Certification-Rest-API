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

final class SubscriptionProductAuditTest extends TestCase
{
    public function test_paid_renewal_extends_the_same_subscription_once(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->assertSame(0, Artisan::call('migrate:fresh', ['--force' => true]));
        $e = Environment::factory()->create();
        $u = User::factory()->create();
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
        DB::table('order_items')->insert(['order_id'=>$o->id,'product_id'=>$p,'quantity'=>1,'price'=>1000,'total'=>1000,'is_subscription'=>1]);
        $handler = new ProcessOrderItems;
        $handler->handle(new OrderCompleted($o));
        $handler->handle(new OrderCompleted($o->fresh()));
        $this->assertDatabaseCount('product_subscriptions', 1);
        $this->assertDatabaseHas('orders', ['id'=>$o->id,'status'=>'completed']);
        $this->assertDatabaseHas('product_subscriptions', ['product_id'=>$p,'status'=>'active']);
        $before = \App\Models\ProductSubscription::firstOrFail();
        $renewal = Order::withoutGlobalScopes()->create(['environment_id'=>$e->id,'user_id'=>$u->id,
            'order_number'=>'ORD-SUB-RENEW-FIXTURE','status'=>'pending','type'=>Order::TYPE_SUBSCRIPTION_PRODUCT,
            'total_amount'=>1000,'currency'=>'XAF']);
        DB::table('order_items')->insert(['order_id'=>$renewal->id,'product_id'=>$p,'quantity'=>1,'price'=>1000,
            'total'=>1000,'is_subscription'=>1]);
        $handler->handle(new OrderCompleted($renewal));
        $handler->handle(new OrderCompleted($renewal->fresh()));
        $after = \App\Models\ProductSubscription::firstOrFail();
        $this->assertDatabaseCount('product_subscriptions', 1);
        $this->assertSame($before->id, $after->id);
        $this->assertTrue($before->ends_at->copy()->addMonth()->equalTo($after->ends_at));
        $this->assertTrue($before->trial_ends_at->equalTo($after->trial_ends_at));
        $this->assertDatabaseHas('orders', ['id'=>$renewal->id,'status'=>'completed']);
        $this->assertDatabaseHas('order_items', ['order_id'=>$renewal->id,'subscription_id'=>$after->id]);
    }
}
