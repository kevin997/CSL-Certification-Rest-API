<?php

namespace App\Payments\Olkoo;

use App\Models\Order;
use Illuminate\Support\Facades\DB;

/** A course order may not start a second provider while the first could still capture it. */
final class CheckoutRailClaim
{
    public static function claim(Order $order, string $code): bool
    {
        if (! in_array($order->type, [Order::TYPE_STOREFRONT, Order::TYPE_SALES_FORM], true)) {
            return $code !== LiveCheckout::CODE;
        }
        if (! preg_match('/^[a-z][a-z0-9_]{0,31}$/D', $code)) {
            return false;
        }
        $claim = DB::table('olkoo_checkout_rail_claims')->where([
            'order_id' => $order->id, 'environment_id' => $order->environment_id,
        ]);
        $recorded = $claim->value('gateway_code');
        $canStartOlkoo = config('olkoo-pay-live.checkout_enabled') === true
            && LiveCheckout::binding((int) $order->environment_id) !== null;
        if ($recorded !== null) {
            return $recorded === $code && ($code !== LiveCheckout::CODE || $canStartOlkoo);
        }
        if (! $canStartOlkoo) {
            return $code !== LiveCheckout::CODE;
        }
        DB::table('olkoo_checkout_rail_claims')->insertOrIgnore([
            'order_id' => $order->id, 'environment_id' => $order->environment_id,
            'gateway_code' => $code, 'claimed_at' => now(),
        ]);

        return $claim->value('gateway_code') === $code;
    }
}
