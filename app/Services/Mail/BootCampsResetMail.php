<?php

namespace App\Services\Mail;

use App\Models\User;
use App\Support\Tenancy\EnvironmentContext;
use App\Support\Tenancy\EnvironmentResolver;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final class BootCampsResetMail
{
    public const SPACE = 15;

    private const HOST = 'bootcamps.csl-brands.com';

    public function applies(Request $request): bool
    {
        $ctx = $request->attributes->get(EnvironmentResolver::REQUEST_ATTRIBUTE);
        $space = $ctx instanceof EnvironmentContext ? $ctx->environment : null;

        return (bool) config('olkoo_mail.bootcamps_reset')
            && $request->header('Origin') === 'https://'.self::HOST
            && $ctx instanceof EnvironmentContext
            && $ctx->source === EnvironmentContext::SOURCE_HOST
            && $ctx->host === self::HOST
            && $space?->primary_domain === self::HOST
            && (int) $space->id === self::SPACE
            && (bool) $space->is_active
            && $space->domain_verified_at !== null;
    }

    public function send(User $user, string $token): void
    {
        $url = config('olkoo_mail.endpoint');
        $ca = config('olkoo_mail.ca_file');
        $file = config('olkoo_mail.token_file');
        if (! is_string($url) || ! preg_match('~^https://[a-zA-Z0-9.-]+(?::[0-9]{1,5})?/email$~D', $url)
            || ! is_string($ca) || ! is_file($ca) || ! is_readable($ca)
            || ! is_string($file) || ! is_file($file) || ! is_readable($file)) {
            throw new RuntimeException('Olkoo mail settings unavailable.');
        }

        $bearer = trim((string) @file_get_contents($file, false, null, 0, 200));
        if (! preg_match('/^[A-Za-z0-9_-]{43,160}$/D', $bearer)) {
            throw new RuntimeException('Olkoo mail authentication unavailable.');
        }

        // Keep the existing Laravel notification, URL callback and selected locale.
        $message = (new ResetPassword($token))->toMail($user);
        $key = 'kursa-reset:'.hash_hmac('sha256', $token, (string) config('app.key'));
        $response = Http::withOptions(['verify' => $ca, 'allow_redirects' => false, 'proxy' => ''])
            ->withToken($bearer)->withHeader('Idempotency-Key', $key)
            ->acceptJson()->connectTimeout(2)->timeout(6)->post($url, [
                'To' => $user->getEmailForPasswordReset(),
                'Subject' => $message->subject ?: __('Reset Password Notification'),
                'HtmlBody' => $message->render()->toHtml(),
                'ExpiresInSeconds' => 300,
            ]);

        if ($response->status() !== 202
            || $response->json('ErrorCode') !== 0
            || ! is_string($response->json('MessageID'))
            || ! preg_match('/^[0-9a-f-]{36}$/D', $response->json('MessageID'))) {
            throw new RuntimeException('Olkoo mail did not acknowledge the request.');
        }
    }
}
