<?php

namespace App\Payments\Olkoo;

use App\Models\Order;
use Illuminate\Support\Facades\Crypt;
use Throwable;

final class StorefrontCheckoutToken
{
    public static function issue(Order $order): string
    {
        return Crypt::encryptString(json_encode([
            'purpose' => 'olkoo-pay:storefront:live',
            'order' => (int) $order->id, 'space' => (int) $order->environment_id, 'buyer' => (string) $order->user_id,
            'expires' => now()->addHours(12)->timestamp,
        ], JSON_THROW_ON_ERROR));
    }

    public static function matches(mixed $token, Order $order): bool
    {
        if (! is_string($token) || strlen($token) > 1024 || $order->type !== Order::TYPE_STOREFRONT
            || $order->trashed()) {
            return false;
        }
        try {
            $claim = json_decode(Crypt::decryptString($token), true, 8, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return false;
        }

        return is_array($claim) && ($claim['purpose'] ?? null) === 'olkoo-pay:storefront:live'
            && ($claim['order'] ?? null) === (int) $order->id
            && ($claim['space'] ?? null) === (int) $order->environment_id
            && (string) $order->user_id !== '' && ($claim['buyer'] ?? null) === (string) $order->user_id
            && is_int($claim['expires'] ?? null) && $claim['expires'] >= now()->timestamp;
    }
}
