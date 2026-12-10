<?php

return [
    // Release requires paid fulfillment, entitlement, renewal, and client validation.
    'signed_in_tiers' => env('KURSA_MANUAL_SUBSCRIPTION_CHECKOUT', true),
    'stripe_tier_renewals' => env('KURSA_MANUAL_SUBSCRIPTION_CHECKOUT', true),
    // Kept disabled until the exact Tara receipt format is verified in a sandbox.
    'tara_tier_receipts' => env('KURSA_TARA_TIER_RECEIPTS', false),
];
