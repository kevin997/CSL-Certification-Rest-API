<?php

namespace Tests\Feature;

use App\Models\Environment;
use App\Models\Order;
use App\Models\PaymentGatewaySetting;
use App\Models\Transaction;
use App\Models\User;
use App\Services\PaymentService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

final class StripeOneOffWebhookReceiptTest extends TestCase
{
    public function test_signed_stripe_receipt_proves_exact_minor_units_once(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->assertSame(0, Artisan::call('migrate:fresh', ['--force'=>true]));
        Http::preventStrayRequests();
        Queue::fake();
        $host = 'stripe-fixture.csl-brands.com';
        $s = Environment::factory()->create(['primary_domain'=>$host,'domain_verified_at'=>now(),'is_active'=>true]);
        $buyer = User::factory()->create();
        $gateway = PaymentGatewaySetting::withoutGlobalScopes()->forceCreate(['environment_id'=>$s->id,
            'gateway_name'=>'Stripe','code'=>'stripe','status'=>true,'mode'=>'live','settings'=>['api_key'=>'sk_fixture','webhook_secret'=>'whsec_fixture']]);
        $order = Order::withoutGlobalScopes()->forceCreate(['environment_id'=>$s->id,'user_id'=>$buyer->id,
            'order_number'=>'ORD-STRIPE-REHEARSAL','status'=>'pending','type'=>Order::TYPE_STOREFRONT,'currency'=>'XAF','total_amount'=>1000]);
        $id = DB::table('transactions')->insertGetId(['environment_id'=>$s->id,'order_id'=>$order->id,'customer_id'=>$buyer->id,
            'payment_method'=>'stripe','payment_gateway_setting_id'=>$gateway->id,'transaction_id'=>'TXN-STRIPE-REHEARSAL','gateway_transaction_id'=>'pi_fixture',
            'purpose'=>Transaction::PURPOSE_COURSE_SALE,'status'=>'pending','amount'=>1000,'currency'=>'XAF','total_amount'=>1000]);
        $this->mock(PaymentService::class)->shouldReceive('applySettlement')->once()->andReturnUsing(function (Transaction $t) use ($id) {
            $this->assertSame($id, (int) $t->id);
            DB::table('transactions')->where('id',$id)->update(['status'=>'completed']);
        });
        $post = function (string $event, int $units, bool $live) use ($s,$order,$id,$host) {
            $body = json_encode(['id'=>$event,'type'=>'payment_intent.succeeded','data'=>['object'=>[
                'id'=>'pi_fixture','object'=>'payment_intent','status'=>'succeeded','amount'=>$units,'amount_received'=>$units,'livemode'=>$live,'currency'=>'xaf',
                'metadata'=>['transaction_id'=>(string) $id,'order_id'=>(string) $order->id,'environment_id'=>(string) $s->id],
            ]]], JSON_THROW_ON_ERROR);
            $ts = time();
            $sig = hash_hmac('sha256', $ts.'.'.$body,'whsec_fixture');

            return $this->call('POST','https://'.$host.'/api/payments/transactions/webhook/stripe/'.$s->id,[],[],[],
                ['CONTENT_TYPE'=>'application/json','HTTP_ACCEPT'=>'application/json','HTTP_STRIPE_SIGNATURE'=>'t='.$ts.',v1='.$sig],$body);
        };
        $post('evt_not_live',1000,false)->assertOk()->assertJsonPath('status','failed');
        $post('evt_wrong',100000,true)->assertOk()->assertJsonPath('status','failed');
        $post('evt_right',1000,true)->assertOk()->assertJsonPath('status','processed');
        $post('evt_right',1000,true)->assertOk()->assertJsonPath('status','duplicate');
        $this->assertDatabaseHas('transactions',['id'=>$id,'status'=>'completed']);
    }
}
