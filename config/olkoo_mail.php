<?php

return [
    'bootcamps_reset' => env('KURSA_OLKOO_MAIL_BOOTCAMPS_RESET', false),
    'endpoint' => env('KURSA_OLKOO_MAIL_ENDPOINT', ''),
    'ca_file' => '/run/secrets/olkoo_mail_ca',
    'token_file' => '/run/secrets/olkoo_mail_token',
];
