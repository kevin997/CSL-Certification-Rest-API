<?php

return [
    'vercel_token' => env('VERCEL_TOKEN'),
    'vercel_project_id' => env('KURSA_VERCEL_PROJECT_ID', 'prj_xYNCF3uDcMXlGSyuAua7oBVaWpKd'),
    'vercel_team_slug' => env('KURSA_VERCEL_TEAM_SLUG', 'kevin997s-projects'),
    'read_token' => env('KURSA_HOSTINGER_DNS_READ_TOKEN'),
    'assignments' => json_decode((string) env('KURSA_VERIFIED_VERCEL_ASSIGNMENTS', '{}'), true) ?: [],
];
