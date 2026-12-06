<?php

namespace Tests\Feature;

use App\Models\SocialAccount;
use App\Models\User;
use App\Services\AuthTokenService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Laravel\Socialite\Contracts\Provider;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Mockery;
use Tests\TestCase;

class SocialAuthSecurityTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config([
            'services.google.client_id' => 'test-google-client-id',
            'services.google.client_secret' => 'test-google-client-secret',
            'services.google.redirect' => 'https://www.sysengacademy.site/api/auth/google/callback',
            'services.github.client_id' => 'test-github-client-id',
            'services.github.client_secret' => 'test-github-client-secret',
            'services.github.redirect' => 'https://www.sysengacademy.site/api/auth/github/callback',
            'app.frontend_url' => 'https://www.sysengacademy.site',
        ]);
    }

    public function test_redirect_generates_hmac_state_pkce_and_binding_cookie(): void
    {
        $response = $this->getJson('/api/auth/google/redirect?json=true');

        $response->assertOk()
            ->assertJsonStructure(['provider', 'url']);

        $url = (string) $response->json('url');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        $this->assertArrayHasKey('state', $query);
        $this->assertStringContainsString('.', $query['state']);
        $this->assertArrayHasKey('code_challenge', $query);
        $this->assertSame('S256', $query['code_challenge_method'] ?? null);

        $bindCookie = $response->getCookie('syseng_oauth_bind', false);
        $this->assertNotNull($bindCookie);
        $this->assertTrue($bindCookie->isHttpOnly());
    }

    public function test_rejects_unsigned_base64_state_with_forged_user_id(): void
    {
        $victim = User::factory()->create(['role' => 'admin']);
        $forgedState = rtrim(strtr(base64_encode(json_encode([
            'provider' => 'google',
            'user_id' => $victim->id,
        ])), '+/', '-_'), '=');

        $response = $this->postJson('/api/auth/google/exchange', [
            'code' => 'fake-code',
            'state' => $forgedState,
        ]);

        $response->assertStatus(400)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'La sesión de autorización OAuth no es válida o expiró.');
    }

    public function test_exchange_never_leaks_internal_exception_details(): void
    {
        config(['services.google.client_secret' => '']);

        $response = $this->postJson('/api/auth/google/exchange', [
            'code' => 'fake-code',
            'state' => 'forged.state',
        ]);

        $response->assertStatus(400);
        $msg = (string) $response->json('message');
        $this->assertStringNotContainsString('CLIENT_SECRET', $msg);
        $this->assertStringNotContainsString('Render', $msg);
    }

    public function test_callback_rejects_missing_or_mismatched_browser_binding_cookie(): void
    {
        $redirectRes = $this->getJson('/api/auth/google/redirect?json=true')->assertOk();
        parse_str((string) parse_url($redirectRes->json('url'), PHP_URL_QUERY), $query);
        $validState = $query['state'];

        // Atacante en otro navegador sin la cookie syseng_oauth_bind
        $response = $this->get('/api/auth/google/callback?state=' . urlencode($validState) . '&code=fake-code');

        $response->assertStatus(400);
        $this->assertStringNotContainsString('SYSENG_OAUTH_SUCCESS', $response->getContent());
    }

    public function test_valid_oauth_callback_issues_httponly_cookies_without_url_token_or_wildcard_postmessage(): void
    {
        $redirectRes = $this->getJson('/api/auth/google/redirect?json=true')->assertOk();
        parse_str((string) parse_url($redirectRes->json('url'), PHP_URL_QUERY), $query);
        $validState = $query['state'];
        $bindCookie = $redirectRes->getCookie('syseng_oauth_bind', false)?->getValue();
        $this->assertNotEmpty($bindCookie);

        $socialiteUser = new SocialiteUser();
        $socialiteUser->id = 'google-' . Str::random(10);
        $socialiteUser->name = 'Usuario OAuth Seguro';
        $socialiteUser->email = 'oauth_user_' . Str::lower(Str::random(8)) . '@gmail.com';
        $socialiteUser->avatar = 'https://example.com/avatar.png';
        $socialiteUser->token = 'provider-access-token';
        $socialiteUser->user = ['email_verified' => true];

        $providerMock = Mockery::mock(\Laravel\Socialite\Two\AbstractProvider::class);
        $providerMock->shouldReceive('stateless')->andReturnSelf();
        $providerMock->shouldReceive('redirectUrl')->andReturnSelf();
        $providerMock->shouldReceive('with')->andReturnSelf();
        $providerMock->shouldReceive('user')->once()->andReturn($socialiteUser);

        Socialite::shouldReceive('driver')->with('google')->andReturn($providerMock);

        $callbackRes = $this->withUnencryptedCookie('syseng_oauth_bind', $bindCookie)
            ->get('/api/auth/google/callback?state=' . urlencode($validState) . '&code=auth-code-123');

        $callbackRes->assertStatus(200)
            ->assertCookie('syseng_token')
            ->assertCookie('syseng_refresh')
            ->assertCookieExpired('syseng_oauth_bind');

        $body = $callbackRes->getContent();
        $this->assertStringContainsString('SYSENG_OAUTH_SUCCESS', $body);
        $this->assertStringNotContainsString('?token=', $body);
        $this->assertStringNotContainsString("postMessage(payload, '*'", $body);
        $this->assertStringContainsString('https://www.sysengacademy.site', $body);

        // Replay con el mismo state debe fallar (single-use)
        $replayRes = $this->withUnencryptedCookie('syseng_oauth_bind', $bindCookie)
            ->get('/api/auth/google/callback?state=' . urlencode($validState) . '&code=auth-code-123');
        $replayRes->assertStatus(400);
    }

    public function test_refresh_token_rotation_and_csrf_origin_enforcement(): void
    {
        $password = 'Segura1234!';
        $user = User::create([
            'name' => 'Usuario Cookie Refresh',
            'email' => 'refresh_' . Str::lower(Str::random(8)) . '@alumno.local',
            'password' => bcrypt($password),
            'role' => 'student',
            'email_verified_at' => now(),
        ]);

        $login = $this->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => $password,
        ])->assertOk();

        $accessToken = $login->getCookie('syseng_token', false)?->getValue();
        $refreshToken = $login->getCookie('syseng_refresh', false)?->getValue();
        $this->assertNotEmpty($accessToken);
        $this->assertNotEmpty($refreshToken);

        // Un origen malicioso haciendo mutación con cookie HttpOnly es bloqueado (403)
        $this->withCredentials()
            ->withUnencryptedCookie('syseng_token', $accessToken)
            ->withHeader('Origin', 'https://evil.example')
            ->postJson('/api/auth/logout')
            ->assertStatus(403);

        // Rotación legítima de refresh token emite cookies nuevas e invalida el refresh anterior
        $refreshRes = $this->withCredentials()
            ->withUnencryptedCookie('syseng_refresh', $refreshToken)
            ->withHeader('Origin', 'https://www.sysengacademy.site')
            ->postJson('/api/auth/refresh');

        $refreshRes->assertOk()
            ->assertCookie('syseng_token')
            ->assertCookie('syseng_refresh');

        $newRefresh = $refreshRes->getCookie('syseng_refresh', false)?->getValue();
        $this->assertNotSame($refreshToken, $newRefresh);

        // Reutilizar el refresh token ya rotado falla con 401
        $this->withCredentials()
            ->withUnencryptedCookie('syseng_refresh', $refreshToken)
            ->withHeader('Origin', 'https://www.sysengacademy.site')
            ->postJson('/api/auth/refresh')
            ->assertStatus(401);
    }

    public function test_oauth_linking_blocks_stealing_social_account_from_another_user(): void
    {
        $owner = User::factory()->create(['role' => 'student']);
        $attacker = User::factory()->create(['role' => 'student']);

        $providerId = 'gh-' . Str::random(8);
        SocialAccount::create([
            'user_id' => $owner->id,
            'provider' => 'github',
            'provider_user_id' => $providerId,
            'nickname' => 'ownergh',
            'token' => 'existing-provider-token',
            'scopes' => ['read:user'],
        ]);

        $attackerToken = AuthTokenService::issue($attacker);

        $redirectRes = $this->withHeader('Authorization', "Bearer {$attackerToken}")
            ->getJson('/api/auth/github/redirect?json=true&intent=link')
            ->assertOk();

        parse_str((string) parse_url($redirectRes->json('url'), PHP_URL_QUERY), $query);
        $bindCookie = $redirectRes->getCookie('syseng_oauth_bind', false)?->getValue();

        $socialiteUser = new SocialiteUser();
        $socialiteUser->id = $providerId;
        $socialiteUser->nickname = 'ownergh';
        $socialiteUser->email = $owner->email;
        $socialiteUser->token = 'gh-token';

        $providerMock = Mockery::mock(\Laravel\Socialite\Two\AbstractProvider::class);
        $providerMock->shouldReceive('stateless')->andReturnSelf();
        $providerMock->shouldReceive('redirectUrl')->andReturnSelf();
        $providerMock->shouldReceive('scopes')->andReturnSelf();
        $providerMock->shouldReceive('with')->andReturnSelf();
        $providerMock->shouldReceive('user')->once()->andReturn($socialiteUser);

        Socialite::shouldReceive('driver')->with('github')->andReturn($providerMock);

        $res = $this->withUnencryptedCookie('syseng_oauth_bind', $bindCookie)
            ->get('/api/auth/github/callback?state=' . urlencode($query['state']) . '&code=code-1');

        $res->assertStatus(400);
    }
}
