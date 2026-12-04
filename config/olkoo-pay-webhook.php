<?php

return [
    // Dedicated TEST integration only. No defaults can authorize or sign a webhook.
    'enabled' => env('OLKOO_PAY_TEST_WEBHOOK_ENABLED', false),
    'environment_id' => env('OLKOO_PAY_TEST_WEBHOOK_ENVIRONMENT'),
    'business_id' => env('OLKOO_PAY_TEST_WEBHOOK_BUSINESS_ID'),
    'application_id' => env('OLKOO_PAY_TEST_WEBHOOK_APPLICATION_ID'),
    'key_version' => env('OLKOO_PAY_TEST_WEBHOOK_KEY_VERSION'),
    'secret_base64' => env('OLKOO_PAY_TEST_WEBHOOK_SECRET'),
];
