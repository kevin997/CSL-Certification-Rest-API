<?php

return [
    // Separate from password recovery; no tenants enrolled by default.
    'spaces' => array_values(array_filter(array_map('trim', explode(',', (string) env('KURSA_OLKOO_FORWARD_MAIL_SPACES', ''))))),
    'starts_at' => env('KURSA_OLKOO_FORWARD_MAIL_STARTS_AT'),
];
