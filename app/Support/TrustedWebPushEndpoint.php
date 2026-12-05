<?php

namespace App\Support;

final class TrustedWebPushEndpoint
{
    public static function allows(string $endpoint): bool
    {
        if (strlen($endpoint) > 4096 || preg_match('/[\x00-\x20\x7f\\\\]/', $endpoint)) {
            return false;
        }

        $url = parse_url($endpoint);
        if (! is_array($url) || ($url['scheme'] ?? null) !== 'https'
            || isset($url['user']) || isset($url['pass']) || isset($url['fragment'])
            || (isset($url['port']) && $url['port'] !== 443)
            || ($url['path'] ?? '') === '' || ($url['path'] ?? '') === '/') {
            return false;
        }

        $host = strtolower($url['host'] ?? '');
        if (in_array($host, ['fcm.googleapis.com', 'updates.push.services.mozilla.com'], true)) {
            return true;
        }

        return preg_match('/^[a-z0-9-]+(?:\.[a-z0-9-]+)*\.(?:push\.apple\.com|notify\.windows\.com)$/D', $host) === 1;
    }
}
