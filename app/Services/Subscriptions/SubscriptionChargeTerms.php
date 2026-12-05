<?php

namespace App\Services\Subscriptions;

/** Start a tier payment only if the gateway charge still matches the quoted terms. */
final class SubscriptionChargeTerms
{
    public static function matches(array $terms, mixed $total, string $currency): bool
    {
        $expected = $terms['price'] ?? null;
        if (! is_string($expected) || ! (is_string($total) || is_float($total) || is_int($total))
            || ($terms['version'] ?? null) !== 1 || ($terms['currency'] ?? null) !== $currency
            || ! preg_match('/^\\d{1,12}(?:\\.\\d{1,2})?$/D', $expected)
            || ! preg_match('/^\\d{1,12}(?:\\.\\d{1,2})?$/D', (string) $total)) {
            return false;
        }
        return bccomp($expected, '0', 2) > 0 && bccomp($expected, (string) $total, 2) === 0;
    }
}
