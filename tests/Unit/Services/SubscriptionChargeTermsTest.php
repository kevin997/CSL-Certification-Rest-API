<?php

namespace Tests\Unit\Services;

use App\Services\Subscriptions\SubscriptionChargeTerms;
use PHPUnit\Framework\TestCase;

final class SubscriptionChargeTermsTest extends TestCase
{
    public function test_exact_quoted_charge_passes_and_totals_with_tax_or_currency_mismatch_are_blocked(): void
    {
        $terms = ['version' => 1, 'price' => '10000.00', 'currency' => 'XAF'];
        $this->assertTrue(SubscriptionChargeTerms::matches($terms, '10000', 'XAF'));
        $this->assertFalse(SubscriptionChargeTerms::matches($terms, '11925', 'XAF'));
        $this->assertFalse(SubscriptionChargeTerms::matches($terms, '10000.00', 'USD'));
        $this->assertFalse(SubscriptionChargeTerms::matches($terms, '1e4', 'XAF'));
        $this->assertFalse(SubscriptionChargeTerms::matches($terms, 0, 'XAF'));
    }
}
