<?php

return [
    'study_room_replay' => [
        'enabled' => env('STUDY_ROOM_REPLAY_ENABLED', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'meta_conversions' => [
        // Legacy single-pixel setting. Kept so existing deployments keep
        // working; META_PIXEL_IDS below adds co-existing pixels.
        'pixel_id' => env('META_PIXEL_ID', '1636552768056179'),
        // Comma-separated list of additional pixels (e.g. a brand pixel that
        // sits beside the academy pixel). Every event is mirrored to each id.
        'pixel_ids' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('META_PIXEL_IDS', ''))
        ))),
        // These exact academy hosts may report opted-in native form/Pixel events to
        // this deployment's dataset. Never inherit pixels on arbitrary tenant hosts.
        'attribution_hosts' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('META_ATTRIBUTION_HOSTS', 'bootcamps.csl-brands.com'))
        ))),
        'attribution_pixel_id' => env('META_ATTRIBUTION_PIXEL_ID'),
        'access_token' => env('META_CONVERSIONS_ACCESS_TOKEN'),
        'api_version' => env('META_CONVERSIONS_API_VERSION', 'v23.0'),
        // A separately owned dataset is disabled until the new disclosure and token are ready.
        'bootcamps_partner_enabled' => env('META_BOOTCAMPS_PARTNER_ENABLED', false),
        'bootcamps_partner_access_token' => env('META_BOOTCAMPS_PARTNER_ACCESS_TOKEN'),
        'bootcamps_partner_start_at' => env('META_BOOTCAMPS_PARTNER_START_AT'),
        'bootcamps_partner_environment_id' => (int) env('META_BOOTCAMPS_PARTNER_ENVIRONMENT_ID', 15),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'mailjet' => [
        'key' => env('MAILJET_APIKEY'),
        'secret' => env('MAILJET_APISECRET'),
    ],

    'telegram' => [
        'bot_token' => env('TELEGRAM_BOT_TOKEN'),
        'chat_id' => env('TELEGRAM_CHAT_ID'),
    ],

    'media_service' => [
        'url' => env('MEDIA_SERVICE_URL'),
        'secret' => env('MEDIA_SERVICE_SECRET'),
    ],

    'bunny_stream' => [
        // Master switch. When false (or credentials missing), video uploads fall
        // back to the self-hosted media service.
        'enabled' => env('BUNNY_STREAM_ENABLED', false),
        // Numeric Video Library ID from the Bunny dashboard.
        'library_id' => env('BUNNY_STREAM_LIBRARY_ID'),
        // Video Library API key (Stream → API).
        'api_key' => env('BUNNY_STREAM_API_KEY'),
        // Pull-zone hostname serving the HLS, e.g. "vz-xxxxxxxx.b-cdn.net".
        'cdn_hostname' => env('BUNNY_STREAM_CDN_HOSTNAME'),
        // Token Authentication key of the pull zone (used to sign playlist URLs).
        'token_auth_key' => env('BUNNY_STREAM_TOKEN_AUTH_KEY'),
        // Shared secret we require on the Bunny → API webhook (Bunny doesn't sign).
        'webhook_secret' => env('BUNNY_STREAM_WEBHOOK_SECRET'),
        // Optional collection to file uploads under.
        'collection_id' => env('BUNNY_STREAM_COLLECTION_ID'),
    ],

    'livekit' => [
        'api_key' => env('LIVEKIT_API_KEY'),
        'api_secret' => env('LIVEKIT_API_SECRET'),
        'server_url' => env('LIVEKIT_SERVER_URL', 'ws://localhost:7880'),
    ],

    'ipgeolocation' => [
        'api_key' => env('IPGEOLOCATION_API_KEY'),
    ],

    'vapid' => [
        'public_key' => env('VAPID_PUBLIC_KEY', ''),
        'private_key' => env('VAPID_PRIVATE_KEY', ''),
        'subject' => env('VAPID_SUBJECT', ''),
    ],

    'kafka' => [
        'brokers' => env('KAFKA_BROKERS', 'localhost:29092'),
        'consumer_group' => env('KAFKA_CONSUMER_GROUP', 'csl-certification-consumer'),
        'purchase_topic' => env('KAFKA_PURCHASE_TOPIC', 'purchase.completed'),
    ],

    // WhatsApp sending via the Wachap API (same platform account as shopikat).
    'academy_whatsapp' => [
        'enabled' => env('WAHA_TENANT_ENABLED', false),
        'base_url' => env('WAHA_TENANT_BASE_URL'),
        'api_key' => env('WAHA_TENANT_API_KEY'),
        'api_key_file' => env('WAHA_TENANT_API_KEY_FILE'),
        'pilot_environment_id' => env('WAHA_TENANT_PILOT_ENVIRONMENT_ID'),
    ],

    'waha' => [
        'base_url' => env('WAHA_BASE_URL'),
        'api_key' => env('WAHA_API_KEY'),
        'session' => env('WAHA_SESSION', 'kursa'),
    ],

    'wachap' => [
        'base_url' => env('WACHAP_API_BASE_URL', 'https://api.wachap.com'),
        'token' => env('WACHAP_API_TOKEN'),
        'account_id' => env('WACHAP_ACCOUNT_ID'),
        // Human-like pacing bounds for bulk sends (see App\Support\WhatsAppThrottle).
        'min_delay_ms' => env('WACHAP_MIN_DELAY_MS', 4000),
        'max_delay_ms' => env('WACHAP_MAX_DELAY_MS', 15000),
        // Defaults for postStatus() broadcasts.
        'status_bg' => env('WACHAP_STATUS_BG', '#4F46E5'),
        'status_font' => (int) env('WACHAP_STATUS_FONT', 1),
        'validate_numbers' => (bool) env('WACHAP_VALIDATE_NUMBERS', false),
        'groups' => [
            'support' => env('WACHAP_GROUP_SUPPORT'),
        ],
    ],

    // Company blog (WordPress REST) — primary source for marketing tips/tutorials.
    // Primary source for KURSA tips/guides/email campaigns: the KURSA
    // resources site (product tutorials). Credentials come from the
    // environment; never put application passwords in this file.
    'blog' => [
        'url' => env('BLOG_URL', 'https://resources.csl-brands.com'),
        'username' => env('BLOG_USERNAME'),
        'app_password' => env('BLOG_APP_PASSWORD'),
    ],

    // The general CSL blog — source for WhatsApp STATUS posts, which are
    // published by the openclaw agent (VPS 31.97.179.151), NOT by this app's
    // scheduler (kursa:post-daily-status stays available for manual use).
    'status_blog' => [
        'url' => env('STATUS_BLOG_URL', 'https://blog.csl-brands.com'),
        'username' => env('STATUS_BLOG_USERNAME'),
        'app_password' => env('STATUS_BLOG_APP_PASSWORD'),
    ],

    // Marketing content engine.
    'marketing' => [
        // Documents FeatureInventoryService may mine for sellable "features".
        // Paths are relative to base_path(). Deliberately EMPTY by default:
        // everything under docs/ is internal engineering material, and mining it
        // produced developer jargon in customer-facing WhatsApp broadcasts. Add a
        // path here only if the document is genuinely customer-facing copy.
        // Otherwise the curated FeatureInventoryService::seedFeatures() list is
        // the only source.
        'feature_docs' => array_values(array_filter(
            explode(',', (string) env('MARKETING_FEATURE_DOCS', ''))
        )),
    ],

    // Private Certification API endpoint consumed by KURSA Marketing Service.
    // No default secret: an absent deployment value must deny every request.
    'marketing_service' => [
        'signing_secret' => env('MARKETING_SERVICE_SIGNING_SECRET'),
        'clock_skew_seconds' => (int) env('MARKETING_SERVICE_CLOCK_SKEW_SECONDS', 300),
        'unsubscribe_link_ttl_days' => (int) env('MARKETING_UNSUBSCRIBE_LINK_TTL_DAYS', 30),
    ],

    // Retention engine — locales for bilingual messages and default links.
    'retention' => [
        'locales' => env('RETENTION_LOCALES', 'fr,en'),
        'links' => [
            // No global FRONTEND_URL constant exists in this codebase — the app
            // is multi-tenant and mailables link to each tenant's own
            // Environment::primary_domain (see App\Mail\WelcomeToEnvironment).
            // www.getkursa.space is the PRODUCT LANDING PAGE (CSL-Sales-Website)
            // — it has no /dashboard. KURSA is multi-tenant: instructors and
            // learners each live on their own environment domain, resolved
            // per-target by RetentionLinks. These globals are the fallback and
            // the CTA for broadcast content (group tips / statuses / email
            // campaigns), which address users across ALL tenants at once.
            'panel' => env('RETENTION_LINK_PANEL', 'https://www.getkursa.space'),
            'site' => env('RETENTION_LINK_SITE', 'https://www.getkursa.space'),
            'support_whatsapp' => env('RETENTION_SUPPORT_WHATSAPP'),
        ],
    ],

    'certificate_generation_seed' => [
        'base_url' => env('CERTIFICATE_SERVICE_URL', 'https://gen-certificate.csl-brands.com'),
        'api_key' => env('CERTIFICATE_SERVICE_API_KEY'),
        'bearer_token' => env('CERTIFICATE_SERVICE_TOKEN'),
        'username' => env('CERTIFICATE_SERVICE_USERNAME'),
        'password' => env('CERTIFICATE_SERVICE_PASSWORD'),
        'verify_ssl' => (bool) env('CERTIFICATE_SERVICE_VERIFY_SSL', true),
        'timeout' => (int) env('CERTIFICATE_SERVICE_TIMEOUT', 30),
    ],

    // Restricted paid document. Use a dedicated identity with access to this file only.
    'paid_google_drive' => [
        'environment_id' => env('PAID_GOOGLE_DRIVE_ENVIRONMENT_ID'),
        'product_id' => env('PAID_GOOGLE_DRIVE_PRODUCT_ID'),
        'sales_form_id' => env('PAID_GOOGLE_DRIVE_FORM_ID'),
        'price_xaf' => env('PAID_GOOGLE_DRIVE_PRICE_XAF'),
        'file_id' => env('PAID_GOOGLE_DRIVE_FILE_ID'),
        'credentials_base64' => env('PAID_GOOGLE_DRIVE_CREDENTIALS_BASE64'),
        'verified_spaces_json' => env('PAID_GOOGLE_DRIVE_VERIFIED_SPACES_JSON'),
    ],

    // Certificate microservice. The endpoint and credentials live on the
    // ThirdPartyService row ('certificate_generation'), not here; this is only
    // the QR destination, which is a deployment decision rather than a tenant one.
    'certificate_generation' => [
        // Base URL of the page a certificate's QR code should open. The access
        // code is appended. Left unset, no QR is requested at all -- the
        // certificate service allow-lists QR hosts (QR_ALLOWED_HOSTS on its
        // side), so sending one it does not recognise fails the whole
        // generation rather than merely omitting the code.
        'qr_verify_base_url' => env('CERTIFICATE_QR_VERIFY_BASE_URL'),
    ],

];
