<?php

namespace App\Support\Tenancy;

use Illuminate\Support\Facades\Http;
use RuntimeException;

final class VercelDomainAttachment
{
    public function __construct(private readonly DomainOwnershipDns $dns = new DomainOwnershipDns) {}

    public function ready(): bool
    {
        return (new VercelDomainPreflight)->canRead((string) config('managed_dns.vercel_token'))
            && preg_match('/^prj_[A-Za-z0-9]+$/D', (string) config('managed_dns.vercel_project_id'))
            && preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/D', (string) config('managed_dns.vercel_team_slug'));
    }

    /** Provider attachment only. Never sets tenant aliases, DNS or TLS state. */
    public function reconcile(string $host, bool $allowVerification = true): array
    {
        if (! $this->ready()) {
            return ['pending', []];
        }
        if (! filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) || ! str_contains($host, '.') || $host !== strtolower($host)) {
            return ['conflict', []];
        }
        $client = Http::withToken((string) config('managed_dns.vercel_token'))->withoutRedirecting()->timeout(8)->acceptJson();
        $project = config('managed_dns.vercel_project_id');
        $scope = ['slug' => config('managed_dns.vercel_team_slug')];
        $root = 'https://api.vercel.com';
        $url = "$root/v9/projects/$project/domains/$host";
        $read = fn () => $client->get($url, $scope);
        $response = $read();
        if ($response->notFound() && $allowVerification) {
            $write = $client->post("$root/v10/projects/$project/domains?".http_build_query($scope), ['name' => $host]);
            if (! $write->successful() && $write->status() !== 409) {
                throw new RuntimeException('Attachment unavailable');
            }
            $response = $read();
            if ($response->notFound() && $write->status() === 409) {
                return ['conflict', []];
            }
        }
        if (! $response->ok()) {
            throw new RuntimeException('Lookup unavailable');
        }
        $domain = $response->json();
        if (($domain['projectId'] ?? null) !== $project || ($domain['name'] ?? null) !== $host
            || !empty($domain['redirect']) || !empty($domain['gitBranch']) || !empty($domain['customEnvironmentId'])) {
            return ['conflict', []];
        }
        $apex = $domain['apexName'] ?? '';
        if (! is_string($apex) || $apex === '' || ($host !== $apex && !str_ends_with($host, '.'.$apex))) {
            throw new RuntimeException('Missing apex');
        }
        $records = [];
        foreach (($domain['verification'] ?? []) as $item) {
            $name = $item['domain'] ?? '';
            $value = $item['value'] ?? '';
            if (($item['type'] ?? '') === 'TXT' && is_string($name) && str_starts_with($name, '_vercel.')
                && ($name === '_vercel.'.$apex || $name === '_vercel.'.$host)
                && is_string($value) && preg_match('/^[!-~]{1,512}$/D', $value)) {
                $records[] = ['type' => 'TXT', 'name' => $name, 'value' => $value];
            }
        }
        if (($domain['verified'] ?? null) !== true && $allowVerification && $records
            && collect($records)->contains(fn ($record) => $this->dns->hasTxt($record['name'], $record['value']))) {
            $verify = $client->post("$url/verify?".http_build_query($scope));
            if ($verify->successful()) {
                return $this->reconcile($host, false);
            }
        }
        $config = $client->get("$root/v6/domains/$host/config", $scope + ['projectIdOrName' => $project]);
        if (! $config->ok()) {
            if ($records) {
                return ['awaiting_verification', $records];
            }
            throw new RuntimeException('DNS configuration unavailable');
        }
        $isApex = $host === $apex;
        foreach (($config->json($isApex ? 'recommendedIPv4' : 'recommendedCNAME') ?? []) as $item) {
            if (! in_array($item['rank'] ?? null, [1, '1'], true)) {
                continue;
            }
            foreach ((array) ($item['value'] ?? []) as $value) {
                if (! is_string($value)) {
                    continue;
                }
                if ($isApex ? filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)
                    : preg_match('/^(?:[a-z0-9-]+\.)+vercel-dns(?:-\d+)?\.com\.?$/Di', $value)) {
                    $records[] = ['type' => $isApex ? 'A' : 'CNAME', 'name' => $host, 'value' => $value];
                }
            }
        }
        $cnames = array_unique(array_map(fn ($record) => strtolower(rtrim($record['value'], '.')),
            array_filter($records, fn ($record) => $record['type'] === 'CNAME')));
        if (count($cnames) > 1) {
            return [($domain['verified'] ?? null) === true ? 'awaiting_dns' : 'awaiting_verification',
                array_values(array_filter($records, fn ($record) => $record['type'] !== 'CNAME'))];
        }
        return [($domain['verified'] ?? null) !== true ? 'awaiting_verification'
            : ($config->json('misconfigured') === false ? 'attached' : 'awaiting_dns'), $records];
    }
}
