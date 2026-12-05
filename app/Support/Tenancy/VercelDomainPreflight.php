<?php

namespace App\Support\Tenancy;

use Illuminate\Support\Facades\Http;

final class VercelDomainPreflight
{
    public function canRead(string $token): bool
    {
        return (bool) preg_match('/^[A-Za-z0-9_-]{20,256}$/D', $token)
            && ! preg_match('/placeholder|not.configured|replace.me|set.me|disabled/i', $token);
    }

    /** @return array{space_id:int,host:string,target:string}|array{} */
    public function assignment(string $host, int $space, string $token, string $project, string $team): array
    {
        if (! $this->canRead($token)
            || ! preg_match('/^([a-z0-9-]{3,63})\.getkursa\.space$/D', $host, $parts)
            || ! TenantDomain::isValidLabel($parts[1]) || TenantDomain::isReservedLabel($parts[1])
            || ! preg_match('/^prj_[A-Za-z0-9]+$/D', $project)
            || ! preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/D', $team)) {
            return [];
        }

        $client = Http::withToken($token)->withoutRedirecting()->timeout(8)->acceptJson();
        $scope = ['slug' => $team];
        $domain = $client->get('https://api.vercel.com/v9/projects/'.rawurlencode($project).'/domains/'.rawurlencode($host), $scope);
        if (! $domain->ok() || $domain->json('projectId') !== $project || $domain->json('name') !== $host
            || $domain->json('verified') !== true || $domain->json('redirect') || $domain->json('gitBranch')
            || $domain->json('customEnvironmentId')) {
            return [];
        }

        $config = $client->get('https://api.vercel.com/v6/domains/'.rawurlencode($host).'/config', $scope + ['projectIdOrName' => $project]);
        $records = $config->ok() ? $config->json('recommendedCNAME') : null;
        if (! is_array($records)) {
            return [];
        }

        $preferred = [];
        foreach ($records as $record) {
            if (! is_array($record) || ! in_array($record['rank'] ?? null, [1, '1'], true) || ! is_string($record['value'] ?? null)) {
                continue;
            }
            $target = strtolower(rtrim($record['value'], '.'));
            if (! preg_match('/^(?:[a-z0-9-]+\.)+vercel-dns(?:-\d+)?\.com$/D', $target)) {
                return [];
            }
            $preferred[$target] = true;
        }

        return count($preferred) === 1 ? ['space_id' => $space, 'host' => $host, 'target' => array_key_first($preferred)] : [];
    }
}
