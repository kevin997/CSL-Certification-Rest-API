<?php

namespace App\Support\Tenancy;

use App\Models\Environment;

final class AttachmentHostname
{
    public static function accepts(string $host): bool
    {
        if (strlen($host) > 253 || ! preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D', $host)) {
            return false;
        }

        $base = TenantDomain::base();
        if (str_ends_with($host, '.'.$base)) {
            $label = substr($host, 0, -strlen('.'.$base));

            return TenantDomain::isValidLabel($label) && ! TenantDomain::isReservedLabel($label)
                && ! in_array($label, ['accounts', 'support', 'console', 'status', 'smtp', 'imap', 'pop', 'mx', 'ftp', 'ns1', 'ns2', 'cdn', 'assets', 'static', 'staging', 'dev', 'dashboard', 'login', 'autodiscover', 'webmail'], true)
                && ! in_array($host, (array) config('tenancy.shared_hosts'), true);
        }

        foreach ([...TenantDomain::knownBases(), 'olkoo.com', 'vercel.app', 'localhost', 'local', 'internal',
            'test', 'example', 'invalid', 'onion', 'arpa', 'lan', 'home', 'corp'] as $suffix) {
            if ($host === $suffix || str_ends_with($host, '.'.$suffix)) {
                return false;
            }
        }

        return true;
    }

    /** Includes inactive tenants and legacy mixed-case JSON aliases. Never resolves via cached active host. */
    public static function belongsToAnotherSpace(string $hostname, int $environmentId): bool
    {
        foreach (Environment::query()->where('id', '!=', $environmentId)
            ->select(['id', 'primary_domain', 'additional_domains'])->lazyById(250) as $space) {
            foreach ($space->getAllDomains() as $existing) {
                if (is_string($existing) && strtolower(rtrim(trim($existing), '.')) === $hostname) {
                    return true;
                }
            }
        }

        return false;
    }
}
