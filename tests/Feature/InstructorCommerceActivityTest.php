<?php

namespace Tests\Feature;

use App\Events\EnvironmentNotification;
use App\Jobs\RecordInstructorCommerceActivity;
use App\Models\Environment;
use App\Models\Order;
use App\Models\User;
use App\Services\PushNotificationService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

final class InstructorCommerceActivityTest extends TestCase
{
    public function test_order_and_verified_payment_are_distinct_private_idempotent_owner_events(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->assertSame(0, Artisan::call('migrate:fresh', ['--force' => true]));
        Queue::fake();
        Event::fake([EnvironmentNotification::class]);
        $a = Environment::factory()->create();
        $b = Environment::factory()->create();
        $buyer = User::factory()->create();
        $order = Order::withoutGlobalScopes()->create(['environment_id'=>$a->id,'user_id'=>$buyer->id,
            'order_number'=>'ORDER-TEST', 'type'=>'sales_form','status'=>'pending','total_amount'=>1000,'currency'=>'XAF']);
        Queue::assertPushed(RecordInstructorCommerceActivity::class, fn ($job) => $job->space === $a->id && $job->orderId === $order->id && $job->receiptId === null);
        $teacher = User::factory()->create();
        $outsider = User::factory()->create();
        $inactive = User::factory()->create();
        foreach ([[$a->id, $teacher->id, 'instructor', true], [$b->id, $outsider->id, 'instructor', true],
                  [$a->id, $buyer->id, 'learner', true], [$a->id, $inactive->id, 'instructor', false]] as [$env,$uid,$role,$active]) {
            DB::table('environment_user')->insert(['environment_id'=>$env,'user_id'=>$uid,'role'=>$role,'is_active'=>$active]);
            $product = DB::table('products')->insertGetId(['environment_id'=>$env,'created_by'=>$uid,'name'=>'Fixture',
                'slug'=>'fixture-'.$uid,'price'=>1000,'currency'=>'XAF','status'=>'active']);
            DB::table('order_items')->insert(['order_id'=>$order->id,'product_id'=>$product,'quantity'=>1,'price'=>1000,'total'=>1000]);
        }
        $push = $this->mock(PushNotificationService::class);
        $push->shouldReceive('sendToUser')->times(4)->withArgs(fn ($space, $user, $payload) =>
            $space === $a->id && in_array($user, [$teacher->id, $a->owner_id], true) && ! isset($payload['data']['order_id']));
        $new = new RecordInstructorCommerceActivity($a->id, $order->id);
        $new->handle($push);
        $new->handle($push);
        (new RecordInstructorCommerceActivity($b->id, $order->id))->handle($push);
        $base = ['order_id'=>$order->id, 'status'=>'completed', 'paid_at'=>now(), 'amount'=>1000,
            'total_amount'=>1000,'currency'=>'XAF','gateway_transaction_id'=>'fixture'];
        foreach ([
            ['environment_id'=>$a->id, 'verified_at'=>null],
            ['environment_id'=>$b->id, 'verified_at'=>now()],
            ['environment_id'=>$a->id, 'verified_at'=>now(), 'total_amount'=>200],
            ['environment_id'=>$a->id, 'verified_at'=>now(), 'currency'=>'USD'],
            ['environment_id'=>$a->id, 'verified_at'=>now(), 'purpose'=>'manual_receipt'],
            ['environment_id'=>$a->id, 'verified_at'=>now(), 'converted_amount'=>1000, 'target_currency'=>'XAF', 'currency'=>'USD'],
            ['environment_id'=>$a->id, 'verified_at'=>now(), 'refunded_at'=>now()],
        ] as $invalid) {
            $id = DB::table('transactions')->insertGetId(array_merge($base, ['transaction_id'=>(string) Str::uuid()], $invalid));
            (new RecordInstructorCommerceActivity($a->id, $order->id, $id))->handle($push);
        }
        $this->assertDatabaseCount('user_notifications', 2);
        $id = DB::table('transactions')->insertGetId($base + ['environment_id'=>$a->id,'transaction_id'=>(string) Str::uuid(), 'verified_at'=>now()]);
        $receipt = \App\Models\Transaction::withoutGlobalScopes()->findOrFail($id);
        $receipt->verified_at = now()->subMinute();
        $receipt->save();
        Queue::assertPushed(RecordInstructorCommerceActivity::class, fn ($job) => $job->space === $a->id && $job->orderId === $order->id && $job->receiptId === $id);
        $confirmed = new RecordInstructorCommerceActivity($a->id, $order->id, $id);
        $confirmed->handle($push);
        $confirmed->handle($push);
        $this->assertDatabaseCount('user_notifications', 4);
        foreach (['instructor_order_placed','instructor_payment_confirmed'] as $type) {
            $this->assertDatabaseHas('user_notifications', ['user_id'=>$a->owner_id,'environment_id'=>$a->id,'type'=>$type]);
            $this->assertDatabaseHas('user_notifications', ['user_id'=>$teacher->id,'environment_id'=>$a->id,'type'=>$type]);
            Event::assertDispatched(EnvironmentNotification::class, fn ($event) => $event->type === $type && $event->userId === $a->owner_id && $event->environmentId === $a->id);
        }
        Event::assertDispatchedTimes(EnvironmentNotification::class, 4);

        // Queue outage cannot turn a successfully persisted order into a failed checkout.
        \Illuminate\Support\Facades\Bus::shouldReceive('dispatch')->once()->andThrow(new \RuntimeException('simulated queue outage'));
        $o = DB::transaction(fn () => Order::withoutGlobalScopes()->create(['environment_id'=>$a->id,'user_id'=>$buyer->id,
            'order_number'=>'ORDER-OUTAGE','type'=>'storefront','status'=>'pending','total_amount'=>1000,'currency'=>'XAF']));
        $this->assertDatabaseHas('orders', ['id'=>$o->id,'order_number'=>'ORDER-OUTAGE']);
    }

    public function test_normalized_tara_receipt_keeps_usd_order_identity(): void
    {
        self::assertSame('sqlite', config('database.default'));
        self::assertSame(':memory:', config('database.connections.sqlite.database'));
        self::assertSame(0, Artisan::call('migrate:fresh', ['--force' => true]));
        Queue::fake();
        Event::fake([EnvironmentNotification::class]);
        $space = Environment::factory()->create();
        $buyer = User::factory()->create();
        $order = Order::withoutGlobalScopes()->create(['environment_id'=>$space->id, 'user_id'=>$buyer->id,
            'order_number'=>'ORDER-USD-XAF-EXAMPLE', 'type'=>'sales_form','status'=>'pending','total_amount'=>10,'currency'=>'USD']);
        $row = [
            'environment_id'=>$space->id,'order_id'=>$order->id,'status'=>'completed',
            'transaction_id'=>(string) Str::uuid(),'payment_method'=>'taramoney',
            'amount'=>10,'total_amount'=>10,'currency'=>'USD','expected_amount'=>10,'expected_currency'=>'USD',
            'converted_amount'=>6000,'target_currency'=>'XAF','source_currency'=>'USD',
            'purpose'=>'course_sale','verified_at'=>now(),'paid_at'=>now(),'gateway_transaction_id'=>'tara-fixture',
            'gateway_response'=>json_encode(['paid_amount_xaf'=>6000,'amount'=>10,'currency'=>'USD']),
        ];
        $id = DB::table('transactions')->insertGetId($row);
        $push = $this->mock(PushNotificationService::class);
        $push->shouldReceive('sendToUser')->once()->withArgs(fn ($tenant, $recipient, $payload) =>
            $tenant === $space->id && $recipient === $space->owner_id && !isset($payload['data']['order_id']));
        $event = new RecordInstructorCommerceActivity($space->id,$order->id,$id);
        $event->handle($push);
        $event->handle($push);
        $this->assertDatabaseCount('user_notifications', 1);
        $this->assertDatabaseHas('user_notifications', ['environment_id'=>$space->id,'type'=>'instructor_payment_confirmed']);
    }
}
