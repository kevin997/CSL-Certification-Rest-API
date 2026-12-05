<?php

namespace Tests\Feature;

use App\Models\Environment;
use App\Models\Order;
use App\Models\PaymentGatewaySetting;
use App\Models\Transaction;
use App\Models\User;
use App\Services\PaymentGateways\PaystackNigeriaCheckout;
use App\Services\PaymentService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Mockery;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\TestCase;

final class PaystackNigeriaCheckoutTest extends TestCase
{
    public function test_timeout_reconciles_same_order_and_wrong_space_cannot_settle(): void
    {
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->assertSame(0, Artisan::call('migrate:fresh', ['--force'=>true]));
        config(['paystack-checkout.sandbox'=>true]);
        $space = Environment::factory()->create();
        $other = Environment::factory()->create();
        $learner = User::factory()->create();
        session(['current_environment_id'=>$space->id]);

        $gateway = PaymentGatewaySetting::withoutGlobalScopes()->forceCreate([
            'environment_id'=>$space->id,'gateway_name'=>'Paystack','code'=>'paystack','status'=>true,'mode'=>'sandbox',
            'settings'=>['api_key'=>'sk_test_fixture','webhook_signing_secrets'=>['whk_fixture'=>'whsec_fixture']],
        ]);
        $order = Order::withoutGlobalScopes()->forceCreate([
            'environment_id'=>$space->id,'user_id'=>$learner->id,'order_number'=>'ORD-PAYSTACK-FIXTURE',
            'status'=>'pending','type'=>Order::TYPE_STOREFRONT,'currency'=>'NGN','total_amount'=>'5000.00',
        ]);
        $id = DB::table('transactions')->insertGetId([
            'environment_id'=>$space->id,'order_id'=>$order->id,'customer_id'=>$learner->id,
            'customer_email'=>'buyer@example.com','transaction_id'=>'TXN-PAYSTACK-FIXTURE','payment_method'=>'paystack',
            'payment_gateway_setting_id'=>$gateway->id,'status'=>'pending','purpose'=>Transaction::PURPOSE_COURSE_SALE,
            'currency'=>'NGN','expected_currency'=>'NGN','amount'=>5000,'total_amount'=>5000,'expected_amount'=>5000,
        ]);

        $settler = Mockery::mock(PaymentService::class);
        $settler->shouldReceive('applySettlement')->once()->withArgs(function (Transaction $txn, string $status, array $receipt) use ($id) {
            return (int) $txn->id === $id && $status === 'success' && $receipt['currency'] === 'NGN';
        })->andReturnUsing(function (Transaction $txn) {
            DB::table('transactions')->where('id', $txn->id)->update(['status'=>'completed']);
        });
        $this->instance(PaymentService::class, $settler);
        Http::preventStrayRequests();
        $n = 0;
        $gets = 0;
        Http::fake(function (Request $request) use (&$n, &$gets, $id) {
            $this->assertTrue($request->hasHeader('Authorization', 'Bearer sk_test_fixture'));
            if ($request->method() === 'POST') {
                $n++;
                $this->assertSame(0, DB::transactionLevel());
                $this->assertSame($request['reference'], DB::table('transactions')->where('id',$id)->value('gateway_transaction_id'));
                throw new ConnectionException('Synthetic lost HTTP response.');
            }
            $gets++;
            $ref = DB::table('transactions')->where('id',$id)->value('gateway_transaction_id');
            $this->assertSame('https://api.paystack.co/transaction/verify/'.$ref, $request->url());

            return Http::response(['status'=>true,'data'=>[
                'status'=>'success','reference'=>$ref,'amount'=>$gets === 1 ? 499999 : 500000,'currency'=>'NGN','domain'=>'test',
            ]]);
        });
        $service = app(PaystackNigeriaCheckout::class);
        $this->assertStatusException(404, fn () => $service->start($other->id, $learner->id, $id));
        $this->assertStatusException(404, fn () => $service->start($space->id, $learner->id+1, $id));
        $this->assertSame('reconcile', $service->start($space->id, $learner->id, $id)['status']);
        $ref = DB::table('transactions')->where('id',$id)->value('gateway_transaction_id');
        $this->assertSame('reconcile', $service->start($space->id, $learner->id, $id)['status']);
        $this->assertSame($ref, DB::table('transactions')->where('id',$id)->value('gateway_transaction_id'));
        $this->assertSame(1, $n);
        $body = json_encode(['event'=>'charge.success','data'=>['reference'=>$ref]], JSON_THROW_ON_ERROR);
        $now = now()->timestamp;
        $signature = "t=$now,v1=whk_fixture:".hash_hmac('sha512', "$now.$body", 'whsec_fixture');
        $this->assertStatusException(404, fn () => $service->acceptSignedWebhook($other->id,$body,$signature));
        $this->assertStatusException(401, fn () => $service->acceptSignedWebhook($space->id,$body.' ',$signature));
        $this->assertSame(0, $gets);
        $this->assertSame('unverified', $service->acceptSignedWebhook($space->id,$body,$signature));
        $this->assertSame('pending', DB::table('transactions')->where('id',$id)->value('status'));
        $this->assertSame('processed', $service->acceptSignedWebhook($space->id,$body,$signature));
        $this->assertSame('duplicate', $service->acceptSignedWebhook($space->id,$body,$signature));
        $this->assertSame(2, $gets);
    }

    private function assertStatusException(int $status, callable $call): void
    {
        try {
            $call();
            $this->fail('Expected HTTP rejection.');
        } catch (HttpExceptionInterface $e) {
            $this->assertSame($status, $e->getStatusCode());
        }
    }
}
