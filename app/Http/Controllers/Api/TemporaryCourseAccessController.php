<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Environment;
use App\Services\Learner\CourseAccessServiceEnvelope;
use App\Services\Learner\TemporaryCourseAccess;
use App\Services\Learner\TemporaryCourseReader;
use App\Support\Tenancy\EnvironmentContext;
use App\Support\Tenancy\EnvironmentResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;

final class TemporaryCourseAccessController extends Controller
{
    public function worker(Request $request, CourseAccessServiceEnvelope $envelope, TemporaryCourseAccess $access, TemporaryCourseReader $reader): JsonResponse
    {
        if (! $this->enabled()) {
            return $this->error('unavailable', 404);
        }

        $host = $request->header('X-Kursa-Course-Host', '');
        $action = $request->header('X-Kursa-Course-Action', '');
        $now = now()->timestamp;
        // Query parameters are not signed. Reject them rather than allow merged Laravel inputs.
        if ($request->getQueryString() !== null || ! $request->isJson() || ! $envelope->verify(
            (string) config('temporary-course-access.signing_key'), $request->getMethod(), $request->getPathInfo(), $host, $action,
            $request->getContent(), $request->header('X-Kursa-Course-Time', ''),
            $request->header('X-Kursa-Course-Nonce', ''), $request->header('X-Kursa-Course-Signature', ''), $now,
            static fn (string $key, int $ttl): bool => Cache::store('redis')->add($key, true, $ttl),
        )) {
            return $this->error('unavailable', 404);
        }

        $space = $this->space($host);
        if (! $space) {
            return $this->error('unavailable', 404);
        }

        if ($action === 'availability') {
            return $this->reply(['available' => true]);
        }

        if ($action === 'start') {
            return $this->reply($access->start((int) $space->id, $host, $now));
        }

        $input = $this->fields($request, [
            'reference' => 'required|string|regex:/\A[0-9a-f]{20}\z/',
            'secret' => 'required|string|regex:/\A[0-9a-f]{64}\z/',
            ...($action === 'redeem'
                ? ['code' => 'required|string|regex:/\A[0-9A-F]{20}\z/']
                : []),
        ]);
        if (! $input) {
            return $this->error('denied', 422);
        }

        if ($action === 'redeem') {
            $secret = $access->redeem((int) $space->id, $host, $input['reference'], $input['secret'], $input['code'], $now);

            return $secret ? $this->reply(['grant_secret' => $secret]) : $this->error('denied', 403);
        }

        $data = $reader->readBound((int) $space->id, $host, $input['reference'], $input['secret'], $now);

        return $data === null ? $this->error('denied', 403) : $this->reply($data);
    }

    public function approve(Request $request, TemporaryCourseAccess $access): JsonResponse
    {
        $host = (string) config('temporary-course-access.host');
        $space = $this->staffSpace($request, $host);
        if (! $space) {
            return $this->error('unavailable', 404);
        }

        // Fortify's existing password confirmation is checked on the current
        // session. Do not accept a client-set freshness timestamp or a bearer token.
        $confirmed = $request->hasSession() ? $request->session()->get('auth.password_confirmed_at') : null;
        $now = now()->timestamp;
        if (! is_int($confirmed) || $confirmed < $now - 300 || $confirmed > $now
            || ! ($request->user()?->currentAccessToken() instanceof \Laravel\Sanctum\TransientToken)) {
            return $this->error('confirmation_required', 403);
        }

        $input = $this->fields($request, [
            'reference' => 'required|string|regex:/\A[0-9a-f]{20}\z/',
            'enrollment' => 'required|integer|min:1',
            'learner' => 'required|integer|min:1',
            'course' => 'required|integer|min:1',
            'verified_learner' => 'required|accepted',
        ]);
        if (! $input) {
            return $this->error('denied', 422);
        }

        $code = $access->approve((int) $space->id, $host, $input['reference'], (int) $request->user()->id,
            (int) $input['enrollment'], (int) $input['learner'], (int) $input['course'], $now);

        return $code ? $this->reply(['code' => $code]) : $this->error('denied', 403);
    }

    public function revoke(Request $request, TemporaryCourseAccess $access): JsonResponse
    {
        $host = (string) config('temporary-course-access.host');
        $space = $this->staffSpace($request, $host);
        $input = $this->fields($request, ['reference' => 'required|string|regex:/\A[0-9a-f]{20}\z/']);
        if (! $space || ! $input || ! $access->revoke((int) $space->id, $host, $input['reference'], (int) $request->user()->id, now()->timestamp)) {
            return $this->error('denied', 403);
        }

        return $this->reply(['revoked' => true]);
    }

    private function enabled(): bool
    {
        return config('temporary-course-access.enabled') === true
            && strlen((string) config('temporary-course-access.signing_key')) >= 32;
    }

    private function space(string $host): ?Environment
    {
        if ($host === '' || $host !== config('temporary-course-access.host')) {
            return null;
        }

        $space = Environment::query()->whereKey(config('temporary-course-access.environment_id'))
            ->where('is_active', true)->whereNotNull('domain_verified_at')->first();

        return $space?->primary_domain === $host ? $space : null;
    }

    private function staffSpace(Request $request, string $host): ?Environment
    {
        $space = $this->enabled() ? $this->space($host) : null;
        $ctx = $request->attributes->get(EnvironmentResolver::REQUEST_ATTRIBUTE);

        return $space && $ctx instanceof EnvironmentContext && $ctx->host === $host
            && $ctx->source === EnvironmentContext::SOURCE_HOST && (int) $ctx->environment?->id === (int) $space->id
            ? $space : null;
    }

    private function fields(Request $request, array $rules): ?array
    {
        if (! $request->isJson()) {
            return null;
        }

        $raw = json_decode($request->getContent(), true);
        if (! is_array($raw) || array_diff_key($raw, $rules) !== []) {
            return null;
        }

        $validator = Validator::make($raw, $rules);

        return $validator->fails() ? null : $validator->validated();
    }

    private function error(string $code, int $status): JsonResponse
    {
        return $this->reply(['code' => $code], $status);
    }

    private function reply(array $body, int $status = 200): JsonResponse
    {
        return response()->json($body, $status, ['Cache-Control' => 'no-store', 'X-Robots-Tag' => 'noindex']);
    }
}
