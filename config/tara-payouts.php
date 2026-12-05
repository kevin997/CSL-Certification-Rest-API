<?php

return [
    // Enable only after Tara confirms payout access for the funding account.
    'execution_enabled' => env('TARA_PAYOUTS_EXECUTION_ENABLED', false),
];
