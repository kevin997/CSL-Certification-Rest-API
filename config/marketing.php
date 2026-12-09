<?php

/*
|--------------------------------------------------------------------------
| Marketing & retention channels
|--------------------------------------------------------------------------
|
| Transactional email (welcome, password reset, order confirmation, receipts,
| certificates, billing reminders) is always sent. The flags below only gate
| *marketing/retention* messaging so the transactional mailbox cannot be
| exhausted by campaigns, digests, automations or retention nudges.
|
| WhatsApp remains the marketing/retention channel. Set the env vars to true
| to re-enable email/push marketing later.
|
*/

return [
    'email_enabled' => env('MARKETING_EMAIL_ENABLED', false),
    // Platform campaigns must not re-enable legacy digests or retention sends.
    'campaign_email_enabled' => env('MARKETING_CAMPAIGN_EMAIL_ENABLED', false),
    'campaign_queue_connection' => env('MARKETING_CAMPAIGN_QUEUE_CONNECTION'),
    'campaign_from_address' => env('MARKETING_CAMPAIGN_FROM_ADDRESS'),
    'campaign_mailer' => env('MARKETING_CAMPAIGN_MAILER'),
    'campaign_smtp' => [
        'transport' => 'smtp',
        'scheme' => 'smtps',
        'host' => env('OLKOO_MARKETING_SMTP_HOST'),
        'port' => (int) env('OLKOO_MARKETING_SMTP_PORT', 465),
        'username' => env('OLKOO_MARKETING_SMTP_USERNAME'),
        'password' => env('OLKOO_MARKETING_SMTP_PASSWORD'),
        'timeout' => 15,
    ],
    'push_enabled' => env('MARKETING_PUSH_ENABLED', false),
];
