<?php

namespace Tests\Unit\Services;

use App\Services\Subscriptions\TaraTierReceipt;
use PHPUnit\Framework\TestCase;

final class TaraTierReceiptTest extends TestCase
{
    public function test_full_authenticated_receipt_matches_without_truncation(): void
    {
        $payment=['productId'=>'ORDER-X','paymentId'=>'P-5','businessId'=>'B-8','status'=>'SUCCESS','currency'=>'XAF','amount'=>'4500.00'];
        $verify = fn ($row) => TaraTierReceipt::fromStatus(['status'=>'SUCCESS','payload'=>json_encode($row)], 'B-8','ORDER-X','4500.000000');
        self::assertSame('4500', $verify($payment)['paid_amount_xaf']);
        foreach ([['amount'=>'4500.98'],['amount'=>'4.5e3'],['amount'=>4501],['amount'=>null],['currency'=>'XOF'],['currency'=>null],
            ['status'=>'PENDING'],['businessId'=>'other'],['productId'=>'prior'],['paymentId'=>'']] as $change) {
            self::assertNull($verify(array_replace($payment,$change)));
        }
        self::assertNull(TaraTierReceipt::fromStatus(['status'=>'FAILURE','payload'=>$payment], 'B-8','ORDER-X','4500'));
    }
}
