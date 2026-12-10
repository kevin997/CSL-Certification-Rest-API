<?php

namespace App\Services\PaymentGateways;

use App\Models\Transaction;
use PaypalServerSdkLib\Models\Order;

/** Offline receipt validator. No payment calls or writes. */
final class VerifiedPayPalOrderCapture
{
    /** Validate the one-order / one-purchase-unit / one-capture flow KURSA creates. */
    public static function matchCompletedOrder(Order $order, string $orderId, Transaction $transaction): ?array
    {
        if ($orderId === '' || $transaction->gateway_transaction_id !== $orderId || $order->getId() !== $orderId || $order->getStatus() !== 'COMPLETED') {
            return null;
        }

        $units = $order->getPurchaseUnits() ?? [];
        if (count($units) !== 1 || $units[0]->getReferenceId() !== (string) $transaction->id) {
            return null;
        }

        $captures = $units[0]->getPayments()?->getCaptures() ?? [];
        if (count($captures) !== 1) {
            return null;
        }

        $capture = $captures[0];
        $money = $capture->getAmount();
        $id = $capture->getId();
        $amount = $money?->getValue();
        $currency = $money?->getCurrencyCode();
        if ($capture->getStatus() !== 'COMPLETED' || !is_string($id) || $id === ''
            || !is_string($amount) || !preg_match('/^[0-9]+(?:\.[0-9]{1,2})?$/D', $amount)
            || !is_string($currency) || $currency !== strtoupper((string) $transaction->currency)) {
            return null;
        }

        // Compare the actual decimal from PayPal, without rounding a mismatch away.
        [$units, $fraction] = array_pad(explode('.', $amount, 2), 2, '');
        $normalized = (ltrim($units, '0') ?: '0').'.'.str_pad($fraction, 2, '0');
        if ($normalized === '0.00' || $normalized !== (string) $transaction->total_amount) {
            return null;
        }

        return ['order_id' => $orderId, 'capture_id' => $id, 'amount' => $amount, 'currency' => $currency];
    }
}
