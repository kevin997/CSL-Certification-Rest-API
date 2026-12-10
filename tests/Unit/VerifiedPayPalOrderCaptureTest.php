<?php

namespace Tests\Unit;

use App\Models\Transaction;
use App\Services\PaymentGateways\VerifiedPayPalOrderCapture;
use PaypalServerSdkLib\Models\CapturedPayment;
use PaypalServerSdkLib\Models\Money;
use PaypalServerSdkLib\Models\Order;
use PaypalServerSdkLib\Models\PaymentCollection;
use PaypalServerSdkLib\Models\PurchaseUnit;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class VerifiedPayPalOrderCaptureTest extends TestCase
{
    public static function receipts(): array
    {
        return [
            'matched capture' => ['COMPLETED', 'COMPLETED', '10', 'USD', '42', 'ORDER-1', true],
            'approved' => ['APPROVED', 'COMPLETED', '10', 'USD', '42', 'ORDER-1', false],
            'pending capture' => ['COMPLETED', 'PENDING', '10', 'USD', '42', 'ORDER-1', false],
            'no capture' => ['COMPLETED', null, '10', 'USD', '42', 'ORDER-1', false],
            'no money' => ['COMPLETED', 'COMPLETED', null, null, '42', 'ORDER-1', false],
            'empty amount' => ['COMPLETED', 'COMPLETED', '', 'USD', '42', 'ORDER-1', false],
            'empty currency' => ['COMPLETED', 'COMPLETED', '10', '', '42', 'ORDER-1', false],
            'wrong amount' => ['COMPLETED', 'COMPLETED', '9.99', 'USD', '42', 'ORDER-1', false],
            'wrong currency' => ['COMPLETED', 'COMPLETED', '10', 'EUR', '42', 'ORDER-1', false],
            'wrong reference' => ['COMPLETED', 'COMPLETED', '10', 'USD', '41', 'ORDER-1', false],
            'wrong order' => ['COMPLETED', 'COMPLETED', '10', 'USD', '42', 'ORDER-2', false],
        ];
    }

    #[DataProvider('receipts')]
    public function test_only_a_matching_completed_capture_is_verified(
        string $orderStatus,
        ?string $captureStatus,
        ?string $amount,
        ?string $currency,
        string $reference,
        string $orderId,
        bool $verified
    ): void {
        $transaction = new Transaction;
        $transaction->id = 42;
        $transaction->total_amount = '10.00';
        $transaction->currency = 'USD';
        $transaction->gateway_transaction_id = 'ORDER-1';
        $capture = new CapturedPayment;
        $capture->setId('CAPTURE-1');
        $capture->setStatus($captureStatus);
        $capture->setAmount($amount === null || $currency === null ? null : new Money($currency, $amount));
        $payments = new PaymentCollection;
        $payments->setCaptures($captureStatus === null ? [] : [$capture]);
        $unit = new PurchaseUnit;
        $unit->setReferenceId($reference);
        $unit->setPayments($payments);
        $order = new Order;
        $order->setId($orderId);
        $order->setStatus($orderStatus);
        $order->setPurchaseUnits([$unit]);

        $expected = $verified ? ['order_id' => 'ORDER-1', 'capture_id' => 'CAPTURE-1', 'amount' => $amount, 'currency' => $currency] : null;
        $this->assertSame($expected, VerifiedPayPalOrderCapture::matchCompletedOrder($order, 'ORDER-1', $transaction));
        $this->assertSame($expected, VerifiedPayPalOrderCapture::matchCompletedOrder($order, 'ORDER-1', $transaction), 'Repeated receipt lookup must stay deterministic');
        $this->assertSame('ORDER-1', $transaction->gateway_transaction_id);
        $this->assertNull(VerifiedPayPalOrderCapture::matchCompletedOrder($order, 'CAPTURE-1', $transaction));
    }
}
