<?php

namespace App\Auth;

use App\Models\User;
use App\Services\AuthTokenService;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Auth\GuardHelpers;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Contracts\Auth\UserProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Guard de autenticación stateless basada en JWT (HS256).
 *
 * Acepta el JWT tanto desde cookie HttpOnly (`syseng_token`) como desde
 * cabecera `Authorization: Bearer` (clientes API / pruebas), validando
 * firma, expiración, issuer (`iss`), audience (`aud`), blacklist individual
 * (`jti`) y revocación global por usuario (`jwt.revoked_before.{sub}`).
 */
class JwtGuard implements Guard
{
    use GuardHelpers;

    protected Request $request;

    protected ?string $token = null;

    protected ?object $payload = null;

    protected bool $resolvedFromCookie = false;

    public function __construct(UserProvider $provider, Request $request)
    {
        $this->provider = $provider;
        $this->request = $request;
    }

    /**
     * Guard stateless: el token se revalida en CADA llamada.
     */
    public function user()
    {
        $token = $this->getTokenForRequest();

        if (! $token || ! $this->isValid($this->decode($token))) {
            return $this->user = null;
        }

        $this->token = $token;

        $data = Cache::remember("jwt.user.{$this->payload->sub}", 300, function () {
            return User::find($this->payload->sub)?->getAttributes();
        });

        return $this->user = $data
            ? User::hydrate([$data])->first()
            : null;
    }

    public function token(): ?string
    {
        $this->user();

        return $this->token;
    }

    /**
     * Extrae el JWT crudo para operaciones como blacklist en logout,
     * incluso si fue emitido con expiración reciente.
     */
    public function rawToken(): ?string
    {
        return $this->getTokenForRequest();
    }

    public function authenticatedViaCookie(): bool
    {
        $this->getTokenForRequest();

        return $this->resolvedFromCookie;
    }

    public function validate(array $credentials = []): bool
    {
        return false;
    }

    protected function getTokenForRequest(): ?string
    {
        $this->resolvedFromCookie = false;

        $header = $this->request->header('Authorization', '');
        if (preg_match('/Bearer\s+(.+)$/i', $header, $matches)) {
            $bearer = trim($matches[1]);
            if ($bearer !== '') {
                return $bearer;
            }
        }

        $cookieToken = $this->request->cookies->get(AuthTokenService::accessCookieName());
        if (is_string($cookieToken) && trim($cookieToken) !== '') {
            $this->resolvedFromCookie = true;

            return trim($cookieToken);
        }

        return null;
    }

    protected function decode(string $token): ?object
    {
        try {
            return JWT::decode($token, new Key($this->secret(), 'HS256'));
        } catch (\Throwable) {
            return null;
        }
    }

    protected function isValid(?object $payload): bool
    {
        if (! $payload || ! isset($payload->sub, $payload->exp, $payload->jti, $payload->iat, $payload->iss, $payload->aud)) {
            return false;
        }

        if (($payload->typ ?? 'access') !== 'access') {
            return false;
        }

        if ($payload->exp < time()) {
            return false;
        }

        if (rtrim((string) $payload->iss, '/') !== AuthTokenService::issuer()) {
            return false;
        }

        if ((string) $payload->aud !== AuthTokenService::audience()) {
            return false;
        }

        // Blacklist individual tras logout
        if (Cache::has("jwt.blacklist.{$payload->jti}")) {
            return false;
        }

        // Revocación global tras cambio/restablecimiento de contraseña o cierre global
        $revokedBeforeMs = Cache::get("jwt.revoked_before_ms.{$payload->sub}");
        if (is_numeric($revokedBeforeMs)) {
            $tokenIatMs = isset($payload->iat_ms) ? (int) $payload->iat_ms : ((int) $payload->iat * 1000);
            if ($tokenIatMs <= (int) $revokedBeforeMs) {
                return false;
            }
        }

        $this->payload = $payload;

        return true;
    }

    protected function secret(): string
    {
        return AuthTokenService::secret();
    }
}
