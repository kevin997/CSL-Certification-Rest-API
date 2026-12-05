<?php

namespace App\Services\Subscriptions;

use InvalidArgumentException;

final class StripeTierAmount
{
    // https://docs.stripe.com/currencies#zero-decimal
    private const ZERO_DECIMAL = ['BIF', 'CLP', 'DJF', 'GNF', 'JPY', 'KMF', 'KRW', 'MGA', 'PYG', 'RWF', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'];

    public static function fromMajorUnits(string $amount, string $currency): int
    {
        if (! preg_match('/^([0-9]{1,12})(?:\.([0-9]{1,2}))?$/D', $amount, $match)) {
            throw new InvalidArgumentException('Invalid Stripe subscription amount.');
        }

        $currency = strtoupper($currency);
        $fraction = (int) str_pad($match[2] ?? '', 2, '0');
        $wholeOnly = in_array($currency, self::ZERO_DECIMAL, true) || in_array($currency, ['ISK', 'UGX'], true);
        if ($wholeOnly && $fraction !== 0) {
            throw new InvalidArgumentException('This Stripe currency does not allow fractional charges.');
        }

        $minorUnits = in_array($currency, self::ZERO_DECIMAL, true)
            ? (int) $match[1] : ((int) $match[1] * 100) + $fraction;
        if ($minorUnits <= 0) {
            throw new InvalidArgumentException('Stripe subscription amount must be positive.');
        }

        return $minorUnits;
    }
}
