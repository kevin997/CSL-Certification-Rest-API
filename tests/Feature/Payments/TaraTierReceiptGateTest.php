<?php

namespace Tests\Feature\Payments;

use App\Models\Transaction;
use App\Services\PaymentGateways\TaraMoneyGateway;
use ReflectionMethod;
use Tests\TestCase;

final class TaraTierReceiptGateTest extends TestCase
{
    public function test_receipt_reconciliation_is_disabled_by_default_without_lookup(): void
    {
        $this->assertFalse(config('subscription-checkout.tara_tier_receipts'));
        $transaction = new Transaction;
        $transaction->forceFill(['order_id' => 321, 'environment_id' => 42, 'payment_method' => 'taramoney']);
        $method = new ReflectionMethod(TaraMoneyGateway::class, 'isTierTransaction');
        // A lookup at this point would query the database, for which no tables were created.
        $this->assertFalse($method->invoke(new TaraMoneyGateway, $transaction));

        config(['subscription-checkout.tara_tier_receipts' => true]);
        $transaction->payment_method = 'stripe';
        $this->assertFalse($method->invoke(new TaraMoneyGateway, $transaction));
    }
}
