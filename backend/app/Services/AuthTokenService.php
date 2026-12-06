<?php

namespace App\Services;

use App\Models\User;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Emisión, rotación y revocación de JWTs stateless y tokens de refresh
 * entregados mediante cookies HttpOnly.
 */
class AuthTokenService
{
    public static function issuer(): string
    {
        $configured = rtrim((string) config('app.url', ''), '/');

        return $configured !== '' ? $configured : 'https://www.sysengacademy.site';
    }

    public static function audience(): string
    {
        return (string) config('auth.jwt_audience', 'sysengacademy-spa');
    }

    public static function accessCookieName(): string
    {
        return (string) config('auth.cookie_access_name', 'syseng_token');
    }

    public static function refreshCookieName(): string
    {
        return (string) config('auth.cookie_refresh_name', 'syseng_refresh');
    }

    public static function issue(User $user): string
    {
        $now = time();
        $nowMs = (int) round(microtime(true) * 1000);

        $payload = [
            'iss' => self::issuer(),
            'aud' => self::audience(),
            'typ' => 'access',
            'sub' => $user->id,
            'role' => $user->role,
            'name' => $user->name,
            'email' => $user->email,
            'iat' => $now,
            'iat_ms' => $nowMs,
            'exp' => $now + ((int) config('auth.jwt_ttl', 60) * 60),
            'jti' => (string) Str::uuid(),
        ];

        return JWT::encode($payload, self::secret(), 'HS256');
    }

    public static function issueRefreshToken(User $user): string
    {
        $raw = bin2hex(random_bytes(32));
        $hash = hash('sha256', $raw);
        $ttlMinutes = (int) config('auth.jwt_refresh_ttl', 10080);

        Cache::put("jwt.refresh.{$hash}", [
            'user_id' => $user->id,
            'issued_at_ms' => (int) round(microtime(true) * 1000),
        ], now()->addMinutes($ttlMinutes));

        return $raw;
    }

    /**
     * Valida y rota (single-use) un token de refresh.
     *
     * @return array{user: User, token: string, refresh_token: string}|null
     */
    public static function rotateRefreshToken(?string $rawRefreshToken): ?array
    {
        if (!is_string($rawRefreshToken) || strlen($rawRefreshToken) < 32) {
            return null;
        }

        $hash = hash('sha256', $rawRefreshToken);
        $record = Cache::pull("jwt.refresh.{$hash}");

        if (!is_array($record) || empty($record['user_id'])) {
            return null;
        }

        $userId = (int) $record['user_id'];
        $issuedAtMs = (int) ($record['issued_at_ms'] ?? 0);

        $revokedBeforeMs = Cache::get("jwt.revoked_before_ms.{$userId}");
        if (is_numeric($revokedBeforeMs) && $issuedAtMs <= (int) $revokedBeforeMs) {
            return null;
        }

        $user = User::find($userId);
        if (!$user) {
            return null;
        }

        return [
            'user' => $user,
            'token' => self::issue($user),
            'refresh_token' => self::issueRefreshToken($user),
        ];
    }

    public static function revokeRefreshToken(?string $rawRefreshToken): void
    {
        if (!is_string($rawRefreshToken) || $rawRefreshToken === '') {
            return;
        }

        Cache::forget('jwt.refresh.' . hash('sha256', $rawRefreshToken));
    }

    /**
     * Invalida un JWT de forma inmediata (lo mete en la blacklist hasta su exp).
     */
    public static function blacklist(string $token): void
    {
        try {
            $payload = JWT::decode($token, new Key(self::secret(), 'HS256'));

            $remaining = ($payload->exp ?? 0) - time();

            if ($remaining > 0 && !empty($payload->jti)) {
                Cache::put("jwt.blacklist.{$payload->jti}", true, $remaining);
            }
        } catch (\Throwable) {
            // Token inválido o expirado: nada que bloquear.
        }
    }

    /**
     * Revoca globalmente todos los tokens y refresh tokens emitidos hasta ahora para el usuario.
     */
    public static function revokeAllForUser(int $userId): void
    {
        $ttlMinutes = (int) config('auth.jwt_refresh_ttl', 10080);
        Cache::put("jwt.revoked_before_ms.{$userId}", (int) round(microtime(true) * 1000), now()->addMinutes($ttlMinutes));
        Cache::forget("jwt.user.{$userId}");
        usleep(2000);
    }

    public static function shouldUseSecureCookie(?Request $request = null): bool
    {
        if (app()->environment('production')) {
            return true;
        }

        return $request?->isSecure() ?? false;
    }

    public static function makeAccessCookie(string $jwt, ?Request $request = null): Cookie
    {
        $ttlMinutes = (int) config('auth.jwt_ttl', 60);

        return cookie(
            name: self::accessCookieName(),
            value: $jwt,
            minutes: $ttlMinutes,
            path: '/',
            domain: null,
            secure: self::shouldUseSecureCookie($request),
            httpOnly: true,
            raw: false,
            sameSite: 'lax',
        );
    }

    public static function makeRefreshCookie(string $refreshToken, ?Request $request = null): Cookie
    {
        $ttlMinutes = (int) config('auth.jwt_refresh_ttl', 10080);

        return cookie(
            name: self::refreshCookieName(),
            value: $refreshToken,
            minutes: $ttlMinutes,
            path: '/api/auth',
            domain: null,
            secure: self::shouldUseSecureCookie($request),
            httpOnly: true,
            raw: false,
            sameSite: 'lax',
        );
    }

    /**
     * @return array<int, Cookie>
     */
    public static function forgetAuthCookies(?Request $request = null): array
    {
        $secure = self::shouldUseSecureCookie($request);

        return [
            cookie(self::accessCookieName(), '', -60, '/', null, $secure, true, false, 'lax'),
            cookie(self::refreshCookieName(), '', -60, '/api/auth', null, $secure, true, false, 'lax'),
        ];
    }

    public static function secret(): string
    {
        return config('auth.jwt_secret') ?: (string) config('app.key');
    }
}
