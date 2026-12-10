<?php

namespace Tests\Feature;

use App\Models\Environment;
use App\Models\User;
use App\Services\Mail\BootCampsResetMail;
use App\Support\Tenancy\EnvironmentContext;
use App\Support\Tenancy\EnvironmentResolver;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class BootCampsResetMailTest extends TestCase
{
    public function test_it_requires_verified_bootcamps_context_and_browser_origin(): void
    {
        config(['olkoo_mail.bootcamps_reset' => true]);
        $host = 'bootcamps.csl-brands.com';
        $space = (new Environment)->forceFill([
            'id' => 15, 'primary_domain' => $host, 'is_active' => true, 'domain_verified_at' => now(),
        ]);
        $request = Request::create('/api/forgot-password', 'POST', [], [], [], ['HTTP_ORIGIN' => 'https://'.$host]);
        $request->attributes->set(EnvironmentResolver::REQUEST_ATTRIBUTE, new EnvironmentContext($space, EnvironmentContext::SOURCE_HOST, $host));
        $client = new BootCampsResetMail;
        $this->assertTrue($client->applies($request));
        $request->headers->set('Origin', 'https://some-other-space.example');
        $this->assertFalse($client->applies($request));
        $request->headers->set('Origin', 'https://'.$host);
        $space->forceFill(['id' => 16]);
        $this->assertFalse($client->applies($request));
        $space->forceFill(['id' => 15, 'domain_verified_at' => null]);
        $this->assertFalse($client->applies($request));
    }

    public function test_it_uses_the_existing_link_and_validates_acknowledgment(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'olkoo-mail-test');
        file_put_contents($path, str_repeat('A', 43));
        $original = ResetPassword::$createUrlCallback;
        try {
            config(['olkoo_mail.endpoint' => 'https://relay.example.invalid/email', 'olkoo_mail.token_file' => $path,
                'olkoo_mail.ca_file' => $path, 'app.key' => 'synthetic-test-key']);
            ResetPassword::createUrlUsing(static fn ($user, $token) => 'https://bootcamps.csl-brands.com/auth/reset-password?token='.$token);
            Http::preventStrayRequests();
            Http::fake(['https://relay.example.invalid/email' => Http::response([
                'ErrorCode' => 0, 'MessageID' => 'fbca2630-74c0-42da-8394-334a4e559360',
            ], 202)]);
            $user = (new User)->forceFill(['email' => 'synthetic@example.invalid']);
            $relay = new BootCampsResetMail;
            $relay->send($user, 'synthetic-reset-token');
            Http::assertSent(static fn (ClientRequest $request) =>
                $request->hasHeader('Authorization', 'Bearer '.str_repeat('A', 43))
                && $request->hasHeader('Idempotency-Key', 'kursa-reset:'.hash_hmac('sha256', 'synthetic-reset-token', 'synthetic-test-key'))
                && $request['To'] === 'synthetic@example.invalid'
                && str_contains($request['HtmlBody'], 'https://bootcamps.csl-brands.com/auth/reset-password?token=synthetic-reset-token')
                && $request['ExpiresInSeconds'] === 300);
            Http::assertSentCount(1);
            config(['olkoo_mail.endpoint' => 'http://relay.example.invalid/email']);
            $this->expectException(RuntimeException::class);
            $relay->send($user, 'synthetic-reset-token');
        } finally {
            ResetPassword::$createUrlCallback = $original;
            unlink($path);
        }
    }
}
