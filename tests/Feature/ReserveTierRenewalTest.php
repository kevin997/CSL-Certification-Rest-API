<?php

namespace Tests\Feature;

use App\Events\OrderCompleted;
use App\Listeners\ProcessOrderItems;
use App\Models\Environment;
use App\Models\Order;
use App\Models\PaymentGatewaySetting;
use App\Models\User;
use App\Services\Subscriptions\ReserveTierRenewal;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\TestCase;

final class ReserveTierRenewalTest extends TestCase
{
    public function test_reservation_copies_paid_terms_and_ignores_changed_catalog_price(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->assertSame(0, Artisan::call('migrate:fresh', ['--force' => true]));
        $e = Environment::factory()->create();
        $u = User::factory()->create();
        DB::table('environment_user')->insert(['environment_id' => $e->id, 'user_id' => $u->id, 'role' => 'learner']);
        session(['current_environment_id' => $e->id]);
        $t = DB::table('templates')->insertGetId(['environment_id' => $e->id, 'created_by' => $u->id, 'title' => 'Fixture template']);
        $c = DB::table('courses')->insertGetId(['environment_id' => $e->id, 'template_id' => $t, 'title' => 'Fixture course', 'created_by' => $u->id]);
        $p = DB::table('products')->insertGetId(['environment_id' => $e->id, 'created_by' => $u->id,
            'name' => 'Fixture subscription', 'slug' => 'fixture-subscription', 'price' => 1000, 'currency' => 'XAF', 'status' => 'active',
            'is_subscription' => 1, 'subscription_interval' => 'monthly', 'subscription_interval_count' => 1, 'trial_days' => 7]);
        DB::table('product_courses')->insert(['product_id' => $p, 'course_id' => $c]);
        $o = Order::withoutGlobalScopes()->create(['environment_id' => $e->id, 'user_id' => $u->id,
            'order_number' => 'ORD-SUB-FIXTURE', 'status' => 'pending', 'type' => Order::TYPE_SUBSCRIPTION_PRODUCT,
            'total_amount' => 1000, 'currency' => 'XAF']);

        $planId = DB::table('course_product_plans')->insertGetId(['product_id' => $p, 'name' => 'Annual',
            'price' => 1000, 'currency' => 'XAF', 'interval' => 'yearly', 'interval_count' => 1, 'features' => '[]']);
        DB::table('order_items')->insert(['order_id' => $o->id, 'product_id' => $p, 'quantity' => 1, 'price' => 1000, 'total' => 1000,
            'is_subscription' => 1, 'course_product_plan_id' => $planId, 'course_product_plan_terms' => json_encode([
                'version' => 1, 'product_id' => $p, 'plan_id' => $planId, 'price' => '1000.00', 'currency' => 'XAF', 'interval' => 'yearly', 'interval_count' => 1])]);
        $handler = new ProcessOrderItems;
        try {
            $handler->handle(new OrderCompleted($o));
            $this->fail('An event cannot stand in for a receipt.');
        } catch (\RuntimeException $evidenceError) {
            $this->assertSame('A matching verified payment is required for a course plan', $evidenceError->getMessage());
        }
        $this->assertDatabaseCount('paid_course_periods', 0);
        $this->assertDatabaseCount('product_subscriptions', 0);
        $receipt = DB::table('transactions')->insertGetId(['order_id' => $o->id, 'environment_id' => $e->id,
            'transaction_id' => (string) Str::uuid(), 'status' => 'completed', 'verified_at' => now(),
            'paid_at' => now(), 'currency' => 'XAF', 'amount' => 1000, 'total_amount' => 1000, 'gateway_transaction_id' => 'test-reference']);
        $handler->handle(new OrderCompleted($o));
        $handler->handle(new OrderCompleted($o->fresh()));
        $this->assertDatabaseCount('paid_course_periods', 1);
        $this->assertDatabaseHas('enrollments', ['user_id' => $u->id, 'course_id' => $c, 'subscription_only' => true]);

        $gateway = PaymentGatewaySetting::withoutGlobalScopes()->forceCreate([
            'environment_id' => $e->id, 'gateway_name' => 'TaraMoney', 'code' => 'taramoney',
            'display_name' => 'TaraMoney', 'status' => true, 'is_default' => true, 'mode' => 'test', 'sort_order' => 0,
        ]);
        $period = DB::table('paid_course_periods')->first();
        DB::table('course_product_plans')->where('id', $planId)->update(['price' => 9999, 'interval' => 'monthly']);
        $service = app(ReserveTierRenewal::class);
        $order = $service->reserve($e->id, $u->id, $period->product_subscription_id, $period->order_item_id, $gateway->id);
        $repeat = $service->reserve($e->id, $u->id, $period->product_subscription_id, $period->order_item_id, $gateway->id);
        $this->assertSame($order->id, $repeat->id);
        $line = DB::table('order_items')->where('order_id', $order->id)->first();
        $this->assertSame('yearly', json_decode($line->course_product_plan_terms, true)['interval']);
        $this->assertSame('1000.00', json_decode($line->course_product_plan_terms, true)['price']);
        $this->assertDatabaseCount('transactions', 1);
        $this->assertDatabaseCount('tier_renewal_reservations', 1);
        $this->expectException(NotFoundHttpException::class);
        $service->reserve($e->id, $u->id + 1, $period->product_subscription_id, $period->order_item_id, $gateway->id);
    }
}
