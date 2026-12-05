<?php

namespace App\Payments\Olkoo;

use App\Models\Environment;
use App\Support\Tenancy\TenantUrl;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

final class MerchantConnectionService
{
    private const PORTAL = 'https://pay.olkoo.com/business/integrations/kursa';
    public function __construct(private readonly MerchantConnectionBridge $client) {}

    public function enabled(): bool
    {
        return config('olkoo-pay-live.merchant_connection_enabled') === true && $this->client->transportReady()
            && preg_match('#^[A-Za-z0-9_=+/-]{43,128}$#D', $this->key()) === 1;
    }

    public function begin(Environment $space, string $actor): ?string
    {
        if (! $this->enabled() || $actor === '') {
            return null;
        }
        $shared = ! TenantUrl::isLive($space);
        $url = parse_url(TenantUrl::base($space));
        if (! is_array($url) || ($url['scheme'] ?? null) !== 'https' || empty($url['host'])
            || isset($url['port']) || isset($url['user']) || isset($url['fragment']) || isset($url['query'])) {
            return null;
        }
        $site = 'https://'.$url['host'];
        if ($shared && $site !== 'https://app.getkursa.space') {
            return null;
        }
        $state = (string) Str::uuid();
        $verifier = $this->base64url(random_bytes(32));
        DB::table('olkoo_merchant_connection_requests')->insert([
            'state' => $state, 'environment_id' => $space->id, 'actor_id' => $actor,
            'encrypted_verifier' => Crypt::encryptString($verifier), 'expires_at' => now()->addMinutes(10),
        ]);
        $signed = $this->proof((int) $space->id, $state, 'request', [
            'origin' => $site, 'shared' => $shared, 'label' => Str::limit((string) $space->name, 95, ''),
            'challenge' => $this->base64url(hash('sha256', $verifier, true)),
        ]);

        return self::PORTAL.'#request='.rawurlencode($signed);
    }

    public function exchange(int $space, string $actor, string $state, string $code): bool
    {
        if (! $this->enabled() || ! Str::isUuid($state) || ! preg_match('/^[A-Za-z0-9_-]{43}$/D', $code)) {
            return false;
        }
        $request = DB::table('olkoo_merchant_connection_requests')->where([
            'state' => $state, 'environment_id' => $space, 'actor_id' => $actor,
        ])->where('expires_at', '>', now())->first();
        if ($request === null) {
            return false;
        }
        if ($request->completed_at !== null) {
            return $this->connection($space) !== null;
        }
        try {
            $verification = Crypt::decryptString($request->encrypted_verifier);
            $assertion = $this->proof($space, $state, 'exchange', ['code_hash' => hash('sha256', $code)]);
            $binding = $this->client->exchangeConnection($assertion, $code, $verification);
            if (! is_array($binding) || ! Str::isUuid((string) ($binding['channel'] ?? ''))
                || ! Str::isUuid((string) ($binding['business'] ?? '')) || ! Str::isUuid((string) ($binding['app'] ?? ''))
                || ($binding['state'] ?? null) !== 'connected' || ! is_bool($binding['checkout_ready'] ?? null)) {
                return false;
            }
        } catch (Throwable) {
            // Never include the codes, bearer assertion or response in application logs.
            return false;
        }

        return DB::transaction(function () use ($space, $state, $binding): bool {
            Environment::withoutGlobalScopes()->whereKey($space)->whereNull('deleted_at')->lockForUpdate()->firstOrFail();
            $existing = $this->connection($space);
            if ($existing !== null && ($existing->channel_id !== $binding['channel']
                || $existing->business_id !== $binding['business'] || $existing->app_id !== $binding['app'])) {
                return false;
            }
            if ($existing === null) {
                DB::table('olkoo_merchant_connections')->insert([
                    'environment_id' => $space, 'channel_id' => $binding['channel'], 'business_id' => $binding['business'],
                    'app_id' => $binding['app'], 'connected_at' => now(), 'checkout_ready' => $binding['checkout_ready'],
                ]);
            } else {
                DB::table('olkoo_merchant_connections')->where('environment_id', $space)
                    ->update(['checkout_ready' => $binding['checkout_ready']]);
            }
            DB::table('olkoo_merchant_connection_requests')->where('state', $state)->update([
                'completed_at' => now(), 'encrypted_verifier' => '',
            ]);

            return true;
        }, 3);
    }

    public function connection(int $space): ?object
    {
        if (! $this->enabled() && config('olkoo-pay-live.checkout_enabled') !== true) {
            return null;
        }

        return DB::table('olkoo_merchant_connections')->where('environment_id', $space)->first();
    }

    private function proof(int $space, string $state, string $kind, array $extra): string
    {
        $ts = now()->timestamp;

        return JWT::encode([
            'iss' => 'kursa-payment-settings', 'aud' => 'olkoo-pay-merchant-connect',
            'sub' => "kursa:live:space:{$space}", 'jti' => $state, 'iat' => $ts, 'nbf' => $ts - 1,
            'exp' => $ts + ($kind === 'request' ? 570 : 60), 'kind' => $kind,
        ] + $extra, $this->key(), 'HS256');
    }

    private function base64url(string $s): string
    {
        return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    }

    private function key(): string
    {
        return (string) config('olkoo-pay-live.merchant_connection_assertion_secret');
    }
}
