<?php

namespace App\Http\Middleware;

use App\Services\AuthTokenService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Defensa CSRF por validación estricta de Origin/Referer para peticiones
 * mutantes autenticadas mediante cookies HttpOnly.
 */
class EnforceCookieCsrfOrigin
{
    private const SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS'];

    public function handle(Request $request, Closure $next): Response
    {
        if (in_array(strtoupper($request->method()), self::SAFE_METHODS, true)) {
            return $next($request);
        }

        // Si envía explícitamente Authorization: Bearer, no depende de cookie ambient
        $authHeader = (string) $request->header('Authorization', '');
        if (preg_match('/Bearer\s+.+/i', $authHeader)) {
            return $next($request);
        }

        $hasAuthCookie = $request->cookies->has(AuthTokenService::accessCookieName())
            || $request->cookies->has(AuthTokenService::refreshCookieName());

        if (! $hasAuthCookie) {
            return $next($request);
        }

        $origin = trim((string) $request->header('Origin', ''));
        $referer = trim((string) $request->header('Referer', ''));

        $candidateOrigin = '';
        if ($origin !== '') {
            $candidateOrigin = $this->extractOrigin($origin);
        } elseif ($referer !== '') {
            $candidateOrigin = $this->extractOrigin($referer);
        }

        if ($candidateOrigin === '') {
            // En tests unitarios/feature HTTP sin browser real no siempre existe Origin,
            // salvo si se simula un origen inválido. En producción sí debe haber Origin/Referer.
            if (app()->environment('production')) {
                return response()->json([
                    'message' => 'Solicitud bloqueada por política de origen (CSRF).',
                ], 403);
            }

            return $next($request);
        }

        if (! in_array($candidateOrigin, $this->allowedOrigins($request), true)) {
            return response()->json([
                'message' => 'Origen no autorizado para operaciones autenticadas por cookie.',
            ], 403);
        }

        return $next($request);
    }

    /**
     * @return array<int, string>
     */
    private function allowedOrigins(Request $request): array
    {
        $configured = (array) config('cors.allowed_origins', []);
        $origins = array_filter(array_map(fn ($o) => $this->extractOrigin((string) $o), $configured));

        $frontendUrl = rtrim((string) config('app.frontend_url', ''), '/');
        if ($frontendUrl !== '') {
            $origins[] = $this->extractOrigin($frontendUrl);
        }

        $appUrl = rtrim((string) config('app.url', ''), '/');
        if ($appUrl !== '') {
            $origins[] = $this->extractOrigin($appUrl);
        }

        $schemeHost = $request->getSchemeAndHttpHost();
        if ($schemeHost !== '') {
            $origins[] = $this->extractOrigin($schemeHost);
        }

        if (app()->environment('local', 'testing')) {
            $origins[] = 'http://localhost:4200';
            $origins[] = 'http://127.0.0.1:4200';
            $origins[] = 'http://localhost:8000';
            $origins[] = 'http://127.0.0.1:8000';
        }

        return array_values(array_unique(array_filter($origins)));
    }

    private function extractOrigin(string $url): string
    {
        $parts = parse_url(trim($url));
        if (! is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return '';
        }

        $origin = strtolower($parts['scheme'] . '://' . $parts['host']);
        if (! empty($parts['port'])) {
            $origin .= ':' . $parts['port'];
        }

        return $origin;
    }
}
