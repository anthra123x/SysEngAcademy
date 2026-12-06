<?php

namespace App\Modules\Auth\Services;

use App\Models\SocialAccount;
use App\Models\User;
use App\Services\AuthTokenService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Laravel\Socialite\Facades\Socialite;
use RuntimeException;

class SocialAuthService
{
    private const STATE_TTL_SECONDS = 600;

    /**
     * Proveedores soportados oficialmente.
     *
     * @var array<int, string>
     */
    protected array $supportedProviders = ['google', 'github'];

    /**
     * Inicia el flujo OAuth generando state firmado HMAC, PKCE S256 y secreto
     * vinculante en cookie HttpOnly de navegador.
     *
     * @return array{url: string, state: string, binding_secret: string, expires_in: int}
     */
    public function startOAuthRedirect(
        string $provider,
        ?string $scopeType = null,
        ?User $currentUser = null,
        string $mode = 'redirect',
        bool $explicitLink = false
    ): array {
        $this->ensureSupportedProvider($provider);
        $this->ensureProviderConfigured($provider);

        $redirectUri = $this->resolveRedirectUri($provider);
        $nonce = bin2hex(random_bytes(16));
        $bindingSecret = bin2hex(random_bytes(16));
        $codeVerifier = $this->base64UrlEncode(random_bytes(48));
        $codeChallenge = $this->base64UrlEncode(hash('sha256', $codeVerifier, true));

        $now = time();
        $statePayload = $this->base64UrlEncode((string) json_encode([
            'n' => $nonce,
            'p' => $provider,
            'iat' => $now,
            'exp' => $now + self::STATE_TTL_SECONDS,
        ]));
        $signature = hash_hmac('sha256', $statePayload, AuthTokenService::secret());
        $signedState = "{$statePayload}.{$signature}";

        // La vinculación con usuario autenticado únicamente se autoriza desde sesión servidor verificada
        $linkingUserId = ($currentUser && $explicitLink) ? (int) $currentUser->id : null;

        Cache::put("oauth_state_{$nonce}", [
            'provider' => $provider,
            'linking_user_id' => $linkingUserId,
            'scope_type' => $scopeType,
            'mode' => in_array($mode, ['popup', 'redirect'], true) ? $mode : 'redirect',
            'redirect_uri' => $redirectUri,
            'binding_hash' => hash('sha256', $bindingSecret),
            'code_verifier' => $codeVerifier,
            'created_at' => $now,
        ], now()->addSeconds(self::STATE_TTL_SECONDS));

        /** @var \Laravel\Socialite\Two\AbstractProvider $driver */
        $driver = Socialite::driver($provider)->stateless();
        $driver->redirectUrl($redirectUri);

        if ($provider === 'github') {
            if (in_array($scopeType, ['repo', 'public_repo'], true)) {
                $driver->scopes(['read:user', 'user:email', 'public_repo']);
            } else {
                $driver->scopes(['read:user', 'user:email']);
            }
        } elseif ($provider === 'google') {
            $driver->scopes(['openid', 'profile', 'email']);
        }

        $targetUrl = $driver->with([
            'state' => $signedState,
            'code_challenge' => $codeChallenge,
            'code_challenge_method' => 'S256',
        ])->redirect()->getTargetUrl();

        return [
            'url' => $targetUrl,
            'state' => $signedState,
            'binding_secret' => $bindingSecret,
            'expires_in' => self::STATE_TTL_SECONDS,
        ];
    }

    /**
     * Compatibilidad con callers internos: retorna únicamente la URL de redirección.
     */
    public function getRedirectUrl(string $provider, ?string $scopeType = null, ?User $currentUser = null): string
    {
        $started = $this->startOAuthRedirect($provider, $scopeType, $currentUser, 'redirect', $currentUser !== null);

        return $started['url'];
    }

    /**
     * Procesa el callback del proveedor OAuth tras verificar firma HMAC del state,
     * uso único en caché, cookie vinculante del navegador de origen y PKCE.
     */
    public function handleCallback(string $provider, ?string $state = null, ?string $bindingCookie = null): array
    {
        $this->ensureSupportedProvider($provider);
        $this->ensureProviderConfigured($provider);

        $stateData = $this->verifyAndConsumeState($provider, $state, $bindingCookie);

        $linkingUserId = $stateData['linking_user_id'] ?? null;
        $scopeType = $stateData['scope_type'] ?? null;
        $redirectUri = $stateData['redirect_uri'] ?? $this->resolveRedirectUri($provider);
        $codeVerifier = $stateData['code_verifier'] ?? null;

        /** @var \Laravel\Socialite\Two\AbstractProvider $driver */
        $driver = Socialite::driver($provider)->stateless();
        $driver->redirectUrl($redirectUri);
        if (is_string($codeVerifier) && $codeVerifier !== '') {
            $driver->with(['code_verifier' => $codeVerifier]);
        }

        $socialiteUser = $driver->user();

        $providerUserId = (string) $socialiteUser->getId();
        $rawEmail = $socialiteUser->getEmail();
        $name = $socialiteUser->getName() ?: $socialiteUser->getNickname() ?: 'Estudiante';
        $avatar = $socialiteUser->getAvatar();
        $nickname = $socialiteUser->getNickname();
        $accessToken = $socialiteUser->token;
        $refreshToken = $socialiteUser->refreshToken ?? null;
        $expiresIn = $socialiteUser->expiresIn ?? null;

        $emailVerified = false;
        if ($provider === 'google') {
            $rawUser = property_exists($socialiteUser, 'user') && is_array($socialiteUser->user)
                ? $socialiteUser->user
                : [];
            $verifiedFlag = $rawUser['email_verified'] ?? $rawUser['verified_email'] ?? false;
            $emailVerified = filter_var($verifiedFlag, FILTER_VALIDATE_BOOLEAN);
        } elseif ($provider === 'github') {
            if (!empty($accessToken)) {
                $verifiedPrimary = $this->fetchGitHubVerifiedEmail($accessToken);
                if ($verifiedPrimary !== null) {
                    $rawEmail = $verifiedPrimary;
                    $emailVerified = true;
                }
            }
        }

        $email = $rawEmail ? strtolower(trim((string) $rawEmail)) : null;

        // Determinar scopes otorgados
        $grantedScopes = ['read:user', 'user:email'];
        if ($provider === 'github' && in_array($scopeType, ['repo', 'public_repo'], true)) {
            $grantedScopes[] = 'public_repo';
        }

        $socialAccount = SocialAccount::where('provider', $provider)
            ->where('provider_user_id', $providerUserId)
            ->first();

        if ($socialAccount) {
            if ($linkingUserId !== null && (int) $socialAccount->user_id !== (int) $linkingUserId) {
                throw new InvalidArgumentException("Esta cuenta de {$provider} ya está vinculada a otro perfil.");
            }

            $socialAccount->update([
                'nickname' => $nickname ?: $socialAccount->nickname,
                'avatar_url' => $avatar ?: $socialAccount->avatar_url,
                'token' => $accessToken,
                'refresh_token' => $refreshToken ?: $socialAccount->refresh_token,
                'token_expires_at' => $expiresIn ? now()->addSeconds($expiresIn) : $socialAccount->token_expires_at,
                'scopes' => array_values(array_unique(array_merge($socialAccount->scopes ?? [], $grantedScopes))),
            ]);

            $user = $socialAccount->user;
        } else {
            $user = null;

            if ($linkingUserId !== null) {
                $user = User::find((int) $linkingUserId);
                if (!$user) {
                    throw new InvalidArgumentException('No se encontró la cuenta de usuario autorizada para vincular.');
                }
            }

            // Auto-link por correo únicamente si el proveedor confirmó el correo como verificado
            if (!$user && $email && $emailVerified) {
                $user = User::where('email', $email)->first();
            }

            if ($user) {
                if (!$user->email_verified_at && $emailVerified) {
                    $user->email_verified_at = now();
                    $user->save();
                }

                if (empty($user->avatar) && !empty($avatar)) {
                    $user->avatar = $avatar;
                    $user->save();
                }
            } else {
                $user = User::create([
                    'name' => $name,
                    'email' => $email ?: "user_{$providerUserId}@{$provider}.sysengacademy.site",
                    'password' => Hash::make(Str::random(32)),
                    'avatar' => $avatar,
                    'role' => 'student',
                    'email_verified_at' => $emailVerified ? now() : null,
                    'last_activity_date' => now()->toDateString(),
                    'today_study_seconds' => 0,
                    'total_study_seconds' => 0,
                    'xp' => 50,
                ]);
            }

            $socialAccount = SocialAccount::create([
                'user_id' => $user->id,
                'provider' => $provider,
                'provider_user_id' => $providerUserId,
                'nickname' => $nickname,
                'avatar_url' => $avatar,
                'token' => $accessToken,
                'refresh_token' => $refreshToken,
                'token_expires_at' => $expiresIn ? now()->addSeconds($expiresIn) : null,
                'scopes' => $grantedScopes,
            ]);
        }

        $token = AuthTokenService::issue($user);
        $sessionRefreshToken = AuthTokenService::issueRefreshToken($user);

        return [
            'user' => $user->fresh(['socialAccounts']),
            'token' => $token,
            'refresh_token' => $sessionRefreshToken,
            'provider' => $provider,
            'mode' => $stateData['mode'] ?? 'redirect',
            'nickname' => $nickname,
            'has_repo_scope' => in_array('public_repo', $socialAccount->scopes ?? [], true),
            'is_new_user' => $user->wasRecentlyCreated,
        ];
    }

    /**
     * Valida firma HMAC del state, expiración, uso único en caché y secreto vinculante del navegador.
     *
     * @return array<string, mixed>
     */
    protected function verifyAndConsumeState(string $provider, ?string $state, ?string $bindingCookie): array
    {
        if (!is_string($state) || !str_contains($state, '.')) {
            throw new InvalidArgumentException('Parámetro state OAuth faltante o mal formado.');
        }

        [$payloadB64, $providedSig] = explode('.', $state, 2);
        if ($payloadB64 === '' || $providedSig === '') {
            throw new InvalidArgumentException('Firma de state OAuth inválida.');
        }

        $expectedSig = hash_hmac('sha256', $payloadB64, AuthTokenService::secret());
        if (!hash_equals($expectedSig, $providedSig)) {
            throw new InvalidArgumentException('Firma HMAC de state OAuth inválida.');
        }

        $decodedJson = $this->base64UrlDecode($payloadB64);
        $decoded = json_decode((string) $decodedJson, true);
        if (!is_array($decoded) || empty($decoded['n']) || empty($decoded['p']) || empty($decoded['exp'])) {
            throw new InvalidArgumentException('Payload de state OAuth corrupto.');
        }

        if ($decoded['p'] !== $provider) {
            throw new InvalidArgumentException('El proveedor del state OAuth no coincide.');
        }

        if ((int) $decoded['exp'] < time()) {
            throw new InvalidArgumentException('La sesión OAuth ha expirado.');
        }

        $nonce = (string) $decoded['n'];
        $cachedState = Cache::pull("oauth_state_{$nonce}");
        if (!is_array($cachedState) || ($cachedState['provider'] ?? null) !== $provider) {
            throw new InvalidArgumentException('La sesión OAuth ya fue utilizada o expiró.');
        }

        $expectedBindingHash = (string) ($cachedState['binding_hash'] ?? '');
        $providedBindingHash = is_string($bindingCookie) && $bindingCookie !== ''
            ? hash('sha256', $bindingCookie)
            : '';

        if ($expectedBindingHash === '' || $providedBindingHash === '' || !hash_equals($expectedBindingHash, $providedBindingHash)) {
            throw new InvalidArgumentException('Validación de sesión del navegador (CSRF) fallida.');
        }

        return $cachedState;
    }

    protected function resolveRedirectUri(string $provider): string
    {
        $configured = trim((string) config("services.{$provider}.redirect", ''));
        if ($configured !== '' && !str_contains($configured, 'onrender.com')) {
            if (!app()->isLocal() || !str_contains($configured, 'www.sysengacademy.site')) {
                return $configured;
            }
        }

        $baseUrl = rtrim((string) config('app.url', ''), '/');
        if (app()->isLocal() && ($baseUrl === '' || str_contains($baseUrl, 'www.sysengacademy.site'))) {
            $baseUrl = 'http://localhost:8000';
        } elseif ($baseUrl === '') {
            $baseUrl = 'https://www.sysengacademy.site';
        }

        return "{$baseUrl}/api/auth/{$provider}/callback";
    }

    protected function ensureProviderConfigured(string $provider): void
    {
        $clientId = trim((string) config("services.{$provider}.client_id", ''));
        $clientSecret = trim((string) config("services.{$provider}.client_secret", ''));

        if ($clientId === '' || $clientSecret === '') {
            $upper = strtoupper($provider);
            throw new RuntimeException("Credenciales OAuth {$upper}_CLIENT_ID / {$upper}_CLIENT_SECRET no configuradas.");
        }
    }

    /**
     * Consulta la API de correos de GitHub y devuelve únicamente un correo verificado.
     */
    protected function fetchGitHubVerifiedEmail(string $accessToken): ?string
    {
        try {
            $response = Http::withToken($accessToken)
                ->withHeaders(['Accept' => 'application/vnd.github+json'])
                ->timeout(10)
                ->get('https://api.github.com/user/emails');

            if ($response->successful()) {
                $emails = $response->json();
                if (!is_array($emails)) {
                    return null;
                }
                foreach ($emails as $emailItem) {
                    if (!empty($emailItem['primary']) && !empty($emailItem['verified']) && !empty($emailItem['email'])) {
                        return (string) $emailItem['email'];
                    }
                }
                foreach ($emails as $emailItem) {
                    if (!empty($emailItem['verified']) && !empty($emailItem['email'])) {
                        return (string) $emailItem['email'];
                    }
                }
            }
        } catch (\Throwable) {
            // Silencioso: no vincula un correo si no se pudo comprobar verificación
        }

        return null;
    }

    protected function ensureSupportedProvider(string $provider): void
    {
        if (!in_array($provider, $this->supportedProviders, true)) {
            abort(400, "El proveedor de autenticación '{$provider}' no está soportado.");
        }
    }

    private function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private function base64UrlDecode(string $data): string|false
    {
        $b64 = strtr($data, '-_', '+/');
        $pad = strlen($b64) % 4;
        if ($pad > 0) {
            $b64 .= str_repeat('=', 4 - $pad);
        }

        return base64_decode($b64, true);
    }
}
