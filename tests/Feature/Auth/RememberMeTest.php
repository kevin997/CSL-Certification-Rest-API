<?php

namespace Tests\Feature\Auth;

use App\Models\Environment;
use App\Models\EnvironmentUser;
use App\Models\User;
use App\Support\Auth\RememberedBrowser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Cookie;
use Tests\TestCase;

final class RememberMeTest extends TestCase
{
    use RefreshDatabase;

    private const ORIGIN = 'http://localhost:3000';

    private function createMember(): array
    {
        $environment = Environment::factory()->create(['is_active' => true]);
        $user = User::factory()->create(['role' => 'learner']);
        EnvironmentUser::forceCreate([
            'environment_id' => $environment->id,
            'user_id' => $user->id,
            'role' => 'learner',
        ]);

        return [$user, $environment];
    }

    private function login(User $user, Environment $environment, bool $remember): TestResponse
    {
        return $this->withHeaders($this->browserHeaders())->postJson('/api/session/login', [
            'email' => $user->email,
            'password' => 'password',
            'environment_id' => $environment->id,
            'remember_me' => $remember,
        ]);
    }

    private function browserHeaders(): array
    {
        return [
            'Origin' => self::ORIGIN,
            'Referer' => self::ORIGIN.'/auth/login',
            'X-Frontend-Domain' => 'localhost:3000',
        ];
    }

    private function rememberedCookie(TestResponse $response): Cookie
    {
        $matching = array_values(array_filter($response->headers->getCookies(), fn ($cookie) => str_starts_with($cookie->getName(), '__Host-kursa-remember-')));
        self::assertCount(1, $matching);

        return $matching[0];
    }

    private function withoutBrowserSession(): void
    {
        app('session.store')->flush();
        Auth::forgetGuards();
    }

    public function test_remembered_user_can_resume_after_ordinary_session_is_lost_without_refreshing_the_deadline(): void
    {
        [$user, $environment] = $this->createMember();
        $this->freezeTime();
        $deadline = now()->addDays(RememberedBrowser::DAYS)->getTimestamp();

        $login = $this->login($user, $environment, true)
            ->assertOk()
            ->assertJsonPath('remember_until', $deadline);
        $cookie = $this->rememberedCookie($login);
        self::assertTrue($cookie->isHttpOnly());
        self::assertTrue($cookie->isSecure());
        self::assertNull($cookie->getDomain());
        self::assertSame($deadline, $cookie->getExpiresTime());

        $this->withoutBrowserSession();
        $this->travel(2)->days();
        $this->withCredentials()->withUnencryptedCookie($cookie->getName(), $cookie->getValue())
            ->getJson('/api/session/user')
            ->assertOk()
            ->assertJsonPath('user.id', $user->id)
            ->assertJsonPath('environment_id', $environment->id)
            ->assertSessionHas(RememberedBrowser::SESSION_DEADLINE, $deadline);

        $this->travelTo(Carbon::createFromTimestamp($deadline));
        Auth::forgetGuards();
        $this->getJson('/api/session/user')->assertUnauthorized();
    }

    public function test_unchecked_does_not_issue_a_remembered_credential(): void
    {
        [$user, $environment] = $this->createMember();
        $login = $this->login($user, $environment, false)->assertOk()->assertJsonPath('remember_until', null);
        self::assertLessThanOrEqual(time(), $this->rememberedCookie($login)->getExpiresTime());

        $this->withoutBrowserSession();
        $this->getJson('/api/session/user')->assertUnauthorized();
    }

    public function test_logout_revokes_the_remembered_credential(): void
    {
        [$user, $environment] = $this->createMember();
        $cookie = $this->rememberedCookie($this->login($user, $environment, true)->assertOk());

        $this->withoutBrowserSession();
        $logout = $this->withCredentials()->withUnencryptedCookie($cookie->getName(), $cookie->getValue())
            ->postJson('/api/session/logout')
            ->assertOk();
        self::assertLessThanOrEqual(time(), $this->rememberedCookie($logout)->getExpiresTime());

        $this->withoutBrowserSession();
        // Even if the browser has not yet dropped the original cookie, logout revoked it.
        $this->getJson('/api/session/user')->assertUnauthorized();
    }

    public function test_password_change_prevents_a_remembered_sign_in(): void
    {
        [$user, $environment] = $this->createMember();
        $cookie = $this->rememberedCookie($this->login($user, $environment, true)->assertOk());
        $user->forceFill(['password' => Hash::make('new password')])->save();

        $this->withoutBrowserSession();
        $this->withCredentials()->withUnencryptedCookie($cookie->getName(), $cookie->getValue())
            ->getJson('/api/session/user')->assertUnauthorized();
    }

    public function test_a_different_training_space_cannot_restore_the_same_browser_credential(): void
    {
        [$user, $environment] = $this->createMember();
        $cookie = $this->rememberedCookie($this->login($user, $environment, true)->assertOk());

        $this->withoutBrowserSession();
        $this->withCredentials()->withUnencryptedCookie($cookie->getName(), $cookie->getValue())
            ->withHeaders([
                'Origin' => 'http://localhost:3001',
                'Referer' => 'http://localhost:3001/auth/login',
                'X-Frontend-Domain' => 'localhost:3000',
            ])->getJson('/api/session/user')->assertUnauthorized();
    }

    public function test_removing_space_membership_prevents_a_remembered_sign_in(): void
    {
        [$user, $environment] = $this->createMember();
        $cookie = $this->rememberedCookie($this->login($user, $environment, true)->assertOk());
        EnvironmentUser::where('environment_id', $environment->id)->where('user_id', $user->id)->delete();

        $this->withoutBrowserSession();
        $this->withCredentials()->withUnencryptedCookie($cookie->getName(), $cookie->getValue())
            ->getJson('/api/session/user')->assertUnauthorized();
    }

    public function test_cross_domain_token_has_a_server_enforced_expiry_only_for_clients_that_send_the_option(): void
    {
        [$user, $environment] = $this->createMember();
        $this->freezeTime();
        $body = [
            'email' => $user->email,
            'password' => 'password',
            'environment_id' => $environment->id,
            'device_name' => 'remember-test',
        ];

        foreach ([
            [true, now()->addDays(RememberedBrowser::DAYS)],
            [false, now()->addMinutes((int) config('session.lifetime'))],
            [null, null],
        ] as [$remember, $expiresAt]) {
            $payload = $remember === null ? $body : [...$body, 'remember_me' => $remember];
            $result = $this->postJson('/api/tokens', $payload)->assertOk();
            $result->assertJsonPath('expires_at', $expiresAt?->getTimestamp());
            $tokenId = explode('|', $result->json('token'), 2)[0];
            self::assertSame($expiresAt?->getTimestamp(), $user->tokens()->findOrFail($tokenId)->expires_at?->getTimestamp());
            if ($remember === true) {
                $rememberedToken = $result->json('token');
            }
        }
        $this->withToken($rememberedToken)->getJson('/api/session/user')->assertOk();
        Auth::forgetGuards();
        $this->travel(RememberedBrowser::DAYS + 1)->days();
        $this->getJson('/api/session/user')->assertUnauthorized();
    }
}
