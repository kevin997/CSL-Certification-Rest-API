<?php

namespace App\Services\Subscriptions;

use App\Models\Transaction;

final class StripeTierReceipt
{
    public static function matches(Transaction $transaction, array $intent, array $proof): bool
    {
        $id = $intent['id'] ?? null;
        $metadata = $intent['metadata'] ?? null;
        if (($proof['signature_valid'] ?? false) !== true
            || ($proof['gateway'] ?? null) !== 'stripe'
            || ($proof['event_type'] ?? null) !== 'payment_intent.succeeded'
            || $transaction->payment_method !== 'stripe'
            || ! $transaction->payment_gateway_setting_id
            || (int) ($proof['gateway_setting_id'] ?? 0) !== (int) $transaction->payment_gateway_setting_id
            || ! is_string($id) || ! preg_match('/^pi_[A-Za-z0-9_]+$/D', $id)
            || ($transaction->gateway_transaction_id && $id !== $transaction->gateway_transaction_id)
            || ($intent['object'] ?? null) !== 'payment_intent' || ($intent['status'] ?? null) !== 'succeeded'
            || ! is_array($metadata) || ! isset($metadata['transaction_id'], $metadata['order_id'], $metadata['environment_id'])
            || (string) $metadata['transaction_id'] !== (string) $transaction->id
            || (string) $metadata['order_id'] !== (string) $transaction->order_id
            || (string) $metadata['environment_id'] !== (string) $transaction->environment_id
            || ! is_string($intent['currency'] ?? null)
            || ! $transaction->expected_currency
            || strtoupper($intent['currency']) !== strtoupper($transaction->expected_currency)
            || ! is_int($intent['amount_received'] ?? null)) {
            return false;
        }

        try {
            return $intent['amount_received'] === StripeTierAmount::fromMajorUnits(
                (string) $transaction->expected_amount, $transaction->expected_currency,
            );
        } catch (\InvalidArgumentException) {
            return false;
        }
    }
}
