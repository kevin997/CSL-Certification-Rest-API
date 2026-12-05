<?php

namespace App\Services\Subscriptions;

/** Accepts only data obtained through the pinned merchant's authenticated status API, never a browser or webhook body. */
final class TaraTierReceipt
{
    public static function fromStatus(array $envelope, string $business, string $product, string $expectedXaf): ?array
    {
        $payment = $envelope['payload'] ?? null;
        if (is_string($payment)) {
            $payment = json_decode($payment, true);
        }
        if (!is_array($payment) || $business === '' || $product === ''
            || ($envelope['status'] ?? null) !== 'SUCCESS' || ($payment['status'] ?? null) !== 'SUCCESS'
            || !is_string($payment['businessId'] ?? null) || !hash_equals($business, $payment['businessId'])
            || ($payment['productId'] ?? null) !== $product
            || !is_string($payment['currency'] ?? null) || strtoupper($payment['currency']) !== 'XAF'
            || !is_string($payment['paymentId'] ?? null) || trim($payment['paymentId']) === ''
            || strlen($payment['paymentId']) > 191) {
            return null;
        }
        $expected = self::whole($expectedXaf);
        $actual = self::whole($payment['amount'] ?? null);
        if ($expected === null || $actual !== $expected) {
            return null;
        }
        return ['paymentId'=>$payment['paymentId'], 'productId'=>$product, 'paid_currency'=>'XAF', 'paid_amount_xaf'=>$actual];
    }

    private static function whole(mixed $value): ?string
    {
        if (!is_int($value) && !is_string($value)) {
            return null;
        }
        if (!preg_match('/^([1-9][0-9]{0,17})(?:\.0+)?$/D', (string)$value, $matches)) {
            return null;
        }
        return $matches[1];
    }
}
