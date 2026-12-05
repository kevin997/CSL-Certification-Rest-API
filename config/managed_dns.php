<?php

return [
    'read_token' => env('KURSA_HOSTINGER_DNS_READ_TOKEN'),
    'assignments' => json_decode((string) env('KURSA_VERIFIED_VERCEL_ASSIGNMENTS', '{}'), true) ?: [],
];
