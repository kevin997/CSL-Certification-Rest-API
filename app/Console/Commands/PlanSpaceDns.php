<?php

namespace App\Console\Commands;

use App\Models\Environment;
use App\Support\Tenancy\ManagedDnsPlan;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;

final class PlanSpaceDns extends Command
{
    protected $signature = 'environments:plan-dns {space} {host}';
    protected $description = 'Read-only Hostinger DNS plan after manual Vercel assignment';

    public function handle(): int
    {
        $host = strtolower(trim($this->argument('host')));
        $space = filter_var($this->argument('space'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$space || !Environment::query()->whereKey($space)->where('is_active', true)->exists()) {
            $this->error('Active space not found.');
            return self::FAILURE;
        }
        $owners = (function () {
            foreach (Environment::query()->select(['id','primary_domain','additional_domains'])->lazyById() as $env) {
                yield $env->id => $env->getAllDomains();
            }
        })();
        try {
            $result = ManagedDnsPlan::inspect($host, $space, config('managed_dns.assignments', [])[$host] ?? [], $owners, static function () {
                $token = config('managed_dns.read_token');
                if (!$token) {
                    return null;
                }
                $response = Http::withToken($token)->withoutRedirecting()->acceptJson()->timeout(8)
                    ->get('https://developers.hostinger.com/api/dns/v1/zones/getkursa.space');
                return $response->ok() ? $response->json() : null;
            });
        } catch (\Throwable $exception) {
            $this->error('Cannot read space ownership or DNS configuration.');
            return self::FAILURE;
        }
        $this->line($result);
        return str_starts_with($result, 'hold:') || str_starts_with($result, 'conflict:') ? self::FAILURE : self::SUCCESS;
    }
}
