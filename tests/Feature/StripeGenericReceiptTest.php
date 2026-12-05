<?php

namespace Tests\Feature;

use App\Models\PaymentGatewaySetting;
use App\Models\Transaction;
use App\Services\PaymentGateways\StripeGateway;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class StripeGenericReceiptTest extends TestCase
{
    public function test_generic_verification_requires_a_single_matching_captured_provider_receipt(): void
    {
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        Schema::create('transactions', function (Blueprint $t) {
            $t->id();
            foreach (['order_id','environment_id','payment_gateway_setting_id'] as $key) { $t->integer($key); }
            foreach (['payment_method','gateway_transaction_id','currency','total_amount'] as $key) { $t->string($key); }
            $t->softDeletes();
        });
        $row = ['order_id'=>21,'environment_id'=>3,'payment_gateway_setting_id'=>7,'payment_method'=>'stripe',
            'gateway_transaction_id'=>'pi_A123','currency'=>'USD','total_amount'=>'4.50'];
        DB::table('transactions')->insert(['id'=>10]+$row);
        $service = new class {
            public object $receipt;
            public int $calls = 0;
            public function retrieve(string $id, array $params): object { ++$this->calls; return $this->receipt; }
        };
        $baseline = ['id'=>'pi_A123','status'=>'succeeded','currency'=>'usd','livemode'=>false,
            'amount'=>450,'amount_received'=>450,'metadata'=>(object)['transaction_id'=>'10','order_id'=>'21','environment_id'=>'3']];
        $service->receipt = (object)$baseline;
        $gateway = new class extends StripeGateway {
            public function inject($service): void {
                $this->settings = (new PaymentGatewaySetting())->forceFill(['id'=>7,'environment_id'=>3,'mode'=>'sandbox']);
                $this->stripeClient = (object)['paymentIntents'=>$service];
            }
        };
        $gateway->inject($service);
        $this->assertFalse($gateway->processPayment(new Transaction(), ['status'=>'succeeded'])['success']);
        $this->assertFalse($gateway->verifyPayment('pi_notstored')['verified']);
        $this->assertFalse($gateway->verifyPayment('ch_A123')['verified']);
        $this->assertSame(0,$service->calls);
        $this->assertTrue($gateway->verifyPayment('pi_A123')['verified']);
        foreach ([['status'=>'requires_capture'],['status'=>'processing'],['livemode'=>true],['id'=>'pi_B123'],
            ['currency'=>'eur'],['amount_received'=>449],['amount'=>451],['metadata'=>(object)[]],
            ['metadata'=>(object)['transaction_id'=>10,'order_id'=>21,'environment_id'=>99]]] as $delta) {
            $service->receipt = (object)($delta+$baseline);
            $this->assertFalse($gateway->verifyPayment('pi_A123')['success']);
        }
        $service->receipt = (object)$baseline;
        DB::table('transactions')->insert(['id'=>11]+$row);
        $this->assertFalse($gateway->verifyPayment('pi_A123')['verified']);
    }
}
