<?php

namespace App\Payments\Olkoo;

use App\Models\Order;
use Illuminate\Support\Facades\DB;

final class LiveQuote
{
    /** Returns exact integers, with no approximate market-rate or provider fallback. */
    public static function forOrder(Order $order): ?array
    {
        $currency = strtoupper((string) $order->currency);
        $raw = $order->getRawOriginal('total_amount');
        $source = self::minor($raw, $currency);
        if ($source === null) {
            return null;
        }
        if ($currency === 'XAF') {
            $xaf = $source;
            $rate = null;
        } elseif ($currency === 'USD') {
            // A merchant-approved FX rate in milli-XAF per USD, with a hard end time.
            // Store it as an integer and never pull indicative reference rates for checkout.
            $binding = LiveCheckout::binding((int) $order->environment_id);
            if ($binding === null || (int) config('olkoo-pay-live.usd_offer_environment_id') !== (int) $order->environment_id
                || config('olkoo-pay-live.usd_offer_business_id') !== $binding['business']) {
                return null;
            }
            $rate = (int) config('olkoo-pay-live.usd_xaf_rate_milli');
            $expires = (int) config('olkoo-pay-live.usd_xaf_rate_expires_at');
            if ($rate < 100000 || $rate > 1500000 || $expires < now()->timestamp ||
                $expires > now()->addDays(7)->timestamp) {
                return null;
            }
            $xaf = intdiv($source * $rate + 50000, 100000);
        } else {
            return null;
        }
        $minimum = (int) config('olkoo-pay-live.minimum_xaf');
        $maximum = (int) config('olkoo-pay-live.maximum_xaf');
        if ($minimum <= 0 || $maximum < $minimum || $xaf < $minimum || $xaf > $maximum) {
            return null;
        }

        return ['source_minor' => $source, 'source_currency' => $currency, 'amount_xaf' => $xaf, 'rate_milli' => $rate];
    }

    public static function minor(mixed $amount, string $currency): ?int
    {
        if ((! is_string($amount) && ! is_int($amount) && ! is_float($amount))
            || ! preg_match('/^([0-9]{1,10})(?:\.([0-9]{1,2}))?$/D', (string) $amount, $parts)) {
            return null;
        }
        $fraction = (int) str_pad($parts[2] ?? '', 2, '0');
        $base = (int) $parts[1];
        if ($currency === 'USD') {
            return max(0, $base * 100 + $fraction) ?: null;
        }
        return $currency === 'XAF' && $fraction === 0 && $base > 0 ? $base : null;
    }

    public static function majorString(int $minor, string $currency): string
    {
        return $currency === 'XAF' ? (string) $minor : intdiv($minor, 100).'.'.str_pad((string) ($minor % 100), 2, '0', STR_PAD_LEFT);
    }

    public static function chargeForBuyer(Order $order): ?int
    {
        if (! app(LiveCheckout::class)->configured((int) $order->environment_id)) {
            return null;
        }
        $bound = DB::table('olkoo_pay_live_intents')->where([
            'order_id' => $order->id, 'environment_id' => $order->environment_id,
        ])->value('amount_minor');

        if ($bound !== null) {
            return (int) $bound;
        }
        $binding = LiveCheckout::binding((int) $order->environment_id);
        if ($binding === null || ! LiveOfferScope::allows($order, $binding['business'], $binding['app'])) {
            return null;
        }
        return self::forOrder($order)['amount_xaf'] ?? null;
    }
}
