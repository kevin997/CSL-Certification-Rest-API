<?php

namespace App\Support\Auth;

use App\Models\User;
use App\Services\Devices\DeviceRegistrar;
use App\Support\Tenancy\EnvironmentResolver;
use App\Support\Tenancy\MembershipList;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Cookie as HttpCookie;
use Throwable;

final class RememberedBrowser
{
    public const DAYS = 7;

    public const SESSION_DEADLINE = 'kursa_remember_until';

    public function update(Request $request, User $user, ?int $environmentId): ?int
    {
        // An omitted option is used by older clients; leave their login flow alone.
        if (! $request->has('remember_me')) {
            return null;
        }

        $this->forget($request);

        // Only the first-party browser that supplied its own validated login can opt in.
        $scope = $this->scope($request);
        if (! $request->boolean('remember_me') || ! $scope) {
            return null;
        }

        $expiresAt = now()->addDays(self::DAYS);
        $secret = Str::random(64);

        try {
            if (! Cache::put($this->key($secret), [
                'user' => $user->getKey(),
                'host' => $scope,
                'environment' => $environmentId,
                'device' => $request->header('X-Device-Id'),
                'password' => $this->passwordFingerprint($user),
                'deadline' => $expiresAt->getTimestamp(),
            ], $expiresAt)) {
                return null;
            }
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }

        $request->session()->put(self::SESSION_DEADLINE, $expiresAt->getTimestamp());
        Cookie::queue($this->cookie($scope, $secret, $expiresAt->getTimestamp()));

        return $expiresAt->getTimestamp();
    }

    public function restore(Request $request): void
    {
        $scope = $this->scope($request);
        $secret = $scope ? $this->secret($request, $scope) : null;

        if (! $secret) {
            return;
        }

        try {
            $saved = Cache::get($this->key($secret));
        } catch (Throwable $exception) {
            report($exception);

            return;
        }

        if (! is_array($saved)
            || ($saved['host'] ?? null) !== $scope
            || ($saved['device'] ?? null) !== $request->header('X-Device-Id')
            || ($saved['deadline'] ?? 0) <= now()->getTimestamp()) {
            return;
        }

        $user = User::find($saved['user']);
        if (! $user || ! hash_equals($saved['password'], $this->passwordFingerprint($user))) {
            $this->forget($request);

            return;
        }

        $environmentId = $saved['environment'];
        $currentEnvironmentId = $request->attributes->get(EnvironmentResolver::REQUEST_ATTRIBUTE)?->environment?->id;
        if ($currentEnvironmentId !== null && (int) $currentEnvironmentId !== $environmentId) {
            $this->forget($request);

            return;
        }

        if ($environmentId !== null) {
            if (! MembershipList::activeIdsFor($user)->contains($environmentId)) {
                $this->forget($request);

                return;
            }

            // Apply the same device rules as the original password login.
            app(DeviceRegistrar::class)->registerFromRequest($request, $user, $environmentId);
        }

        $guard = Auth::guard('web');
        $guard->login($user);
        $request->session()->regenerate();
        $request->session()->put([
            self::SESSION_DEADLINE => $saved['deadline'],
            'password_hash_web' => $guard->hashPasswordForCookie($user->getAuthPassword()),
        ]);

        if ($environmentId !== null) {
            $request->session()->put('current_environment_id', $environmentId);
        } else {
            $request->session()->forget('current_environment_id');
        }
    }

    public function forget(Request $request): void
    {
        $request->session()->forget(self::SESSION_DEADLINE);

        if (! $scope = $this->scope($request)) {
            return;
        }

        if ($secret = $this->secret($request, $scope)) {
            // Do not report a successful logout if server-side revocation failed.
            Cache::forget($this->key($secret));
        }

        Cookie::queue($this->cookie($scope, null, 0));
    }

    private function scope(Request $request): ?string
    {
        $origin = $request->headers->get('Origin') ?: $request->headers->get('Referer');
        if (! $origin || ! ($host = parse_url($origin, PHP_URL_HOST))) {
            return null;
        }

        if ($port = parse_url($origin, PHP_URL_PORT)) {
            $host .= ':'.$port;
        }

        $host = strtolower($host);

        // A different space's frontend-domain header cannot select its remember cookie.
        return $host === app(EnvironmentResolver::class)->frontendHost($request) ? $host : null;
    }

    private function secret(Request $request, string $scope): ?string
    {
        $value = $request->cookies->get($this->cookieName($scope));

        return is_string($value) && preg_match('/^[a-zA-Z0-9]{64}$/D', $value) ? $value : null;
    }

    private function key(string $secret): string
    {
        return 'kursa:remembered-browser:'.hash('sha256', $secret);
    }

    private function cookieName(string $scope): string
    {
        return '__Host-kursa-remember-'.substr(hash('sha256', $scope), 0, 24);
    }

    private function cookie(string $scope, ?string $value, int $expires): HttpCookie
    {
        // Host-only, encrypted by the stateful API middleware, never exposed to JavaScript.
        return new HttpCookie($this->cookieName($scope), $value, $expires, '/', null, true, true, false, 'lax');
    }

    private function passwordFingerprint(User $user): string
    {
        return hash_hmac('sha256', (string) $user->getAuthPassword(), (string) config('app.key'));
    }
}
