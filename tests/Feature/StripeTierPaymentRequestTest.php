<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\PaymentGatewaySetting;
use App\Models\Transaction;
use App\Services\PaymentGateways\StripeGateway;
use Mockery;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

final class StripeTierPaymentRequestTest extends TestCase
{
    #[TestWith(['XAF', '1000.00', true, 1000])]
    #[TestWith(['USD', '12.34', true, 1234])]
    #[TestWith(['XAF', '1000.50', true, null])]
    #[TestWith(['XAF', '1000.00', false, 100000])]
    public function test_outgoing_amount_and_idempotency(string $currency, string $total, bool $isTier, ?int $expected): void
    {
        $order = Mockery::mock(Order::class);
        $order->shouldReceive('hasSubscriptionTier')->once()->andReturn($isTier);
        $payment = new class extends Transaction
        {
            public function save(array $options = [])
            {
                return true;
            }
        };
        $payment->forceFill(['id'=>25, 'order_id'=>37, 'transaction_id'=>'TXN-synthetic',
            'environment_id'=>42, 'total_amount'=>$total, 'currency'=>$currency]);
        $payment->setRelation('order', $order);

        $intentService = Mockery::mock();
        if ($expected === null) {
            $intentService->shouldNotReceive('create');
        } else {
            $predicate = Mockery::on(fn ($body) => $body['amount'] === $expected && $body['currency'] === strtolower($currency));
            $intent = (object) ['id'=>'pi_synthetic', 'client_secret'=>'synthetic'];
            if ($isTier) {
                $intentService->shouldReceive('create')->once()->with($predicate, [
                    'idempotency_key'=>'kursa-tier-v1-TXN-synthetic',
                ])->andReturn($intent);
            } else {
                $intentService->shouldReceive('create')->once()->with($predicate)->andReturn($intent);
            }
        }

        $gateway = new class extends StripeGateway
        {
            public function useMock(object $intentService): void
            {
                $this->stripeClient = (object) ['paymentIntents'=>$intentService];
                $this->settings = new PaymentGatewaySetting(['settings'=>[]]);
            }
        };
        $gateway->useMock($intentService);
        $this->assertSame($expected !== null, $gateway->createPayment($payment)['success']);
    }
}
