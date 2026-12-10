<?php

return [
    'enabled' => env('KURSA_TEMPORARY_COURSE_ACCESS_ENABLED', false),
    'host' => env('KURSA_TEMPORARY_COURSE_ACCESS_HOST'),
    'environment_id' => (int) env('KURSA_TEMPORARY_COURSE_ACCESS_SPACE', 0),
    'signing_key' => env('KURSA_TEMPORARY_COURSE_ACCESS_SIGNING_KEY'),
];
