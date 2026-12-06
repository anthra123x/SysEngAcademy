<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Modules\Auth\Services\SocialAuthService;
use App\Services\AuthTokenService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;

class SocialAuthController extends Controller
{
    private const BINDING_COOKIE_NAME = 'syseng_oauth_bind';

    public function __construct(
        protected SocialAuthService $socialAuthService
    ) {}

    /**
     * Genera la redirección OAuth firmada y vinculada a cookie HttpOnly de navegador.
     */
    public function redirect(Request $request, string $provider): JsonResponse|RedirectResponse
    {
        $scopeType = $request->query('scope_type');
        $mode = $request->query('mode', 'redirect') === 'popup' ? 'popup' : 'redirect';
        $explicitLink = filter_var($request->query('intent') === 'link' || $request->query('link') === 'true', FILTER_VALIDATE_BOOLEAN);

        $user = $request->user('jwt') ?: $request->user('sanctum');

        if ($explicitLink && !$user) {
            return response()->json([
                'message' => 'Debes tener una sesión activa para vincular una cuenta social.',
            ], 401);
        }

        try {
            $started = $this->socialAuthService->startOAuthRedirect(
                provider: $provider,
                scopeType: is_string($scopeType) ? $scopeType : null,
                currentUser: $user,
                mode: $mode,
                explicitLink: $explicitLink || ($user !== null && in_array($scopeType, ['repo', 'public_repo'], true))
            );
        } catch (RuntimeException $e) {
            Log::warning("OAuth redirect configuration error ({$provider}): {$e->getMessage()}");

            return response()->json([
                'success' => false,
                'message' => 'La autenticación con ' . ucfirst($provider) . ' no está disponible temporalmente.',
            ], 503);
        }

        $bindingCookie = cookie(
            name: self::BINDING_COOKIE_NAME,
            value: $started['binding_secret'],
            minutes: 10,
            path: '/api/auth',
            domain: null,
            secure: AuthTokenService::shouldUseSecureCookie($request),
            httpOnly: true,
            raw: false,
            sameSite: 'lax'
        );

        if ($request->wantsJson() || $request->query('json') === 'true') {
            return response()->json([
                'provider' => $provider,
                'url' => $started['url'],
            ])->withCookie($bindingCookie);
        }

        return redirect()->away($started['url'])->withCookie($bindingCookie);
    }

    /**
     * Endpoint API para intercambio directo (restringido al mismo flujo firmado HMAC + binding cookie).
     * Nunca expone detalles internos de excepciones en la respuesta HTTP.
     */
    public function exchange(Request $request, string $provider): JsonResponse
    {
        $code = (string) $request->input('code');
        $state = (string) $request->input('state');
        $bindingCookie = $request->cookies->get(self::BINDING_COOKIE_NAME);

        if ($code === '' || $state === '') {
            return response()->json([
                'success' => false,
                'message' => 'La solicitud de autorización OAuth está incompleta.',
            ], 422);
        }

        try {
            $result = $this->socialAuthService->handleCallback($provider, $state, is_string($bindingCookie) ? $bindingCookie : null);

            return response()->json([
                'success' => true,
                'authenticated' => true,
                'user' => $result['user'],
                'has_repo_scope' => $result['has_repo_scope'] ?? false,
            ])
                ->withCookie(AuthTokenService::makeAccessCookie($result['token'], $request))
                ->withCookie(AuthTokenService::makeRefreshCookie($result['refresh_token'], $request))
                ->withCookie($this->forgetBindingCookie($request));
        } catch (InvalidArgumentException $e) {
            Log::warning("OAuth exchange validation rejected ({$provider}): {$e->getMessage()}");

            return response()->json([
                'success' => false,
                'message' => 'La sesión de autorización OAuth no es válida o expiró.',
            ], 400)->withCookie($this->forgetBindingCookie($request));
        } catch (\Throwable $e) {
            Log::warning("OAuth exchange failure ({$provider}): {$e->getMessage()}");

            return response()->json([
                'success' => false,
                'message' => $this->mapPublicErrorMessage($provider, $e),
            ], 400)->withCookie($this->forgetBindingCookie($request));
        }
    }

    /**
     * Procesa el retorno del proveedor OAuth, emite cookies HttpOnly y despacha el evento al SPA.
     */
    public function callback(Request $request, string $provider): Response|JsonResponse
    {
        if ($request->wantsJson() || $request->isJson() || $request->has('exchange')) {
            return $this->exchange($request, $provider);
        }

        $frontendUrl = rtrim((string) config('app.frontend_url', 'https://www.sysengacademy.site'), '/');
        if ($frontendUrl === '') {
            $frontendUrl = 'https://www.sysengacademy.site';
        }
        $targetOrigin = $this->extractOrigin($frontendUrl) ?: 'https://www.sysengacademy.site';

        $state = (string) $request->query('state', $request->input('state', ''));
        $bindingCookie = $request->cookies->get(self::BINDING_COOKIE_NAME);

        try {
            $result = $this->socialAuthService->handleCallback(
                $provider,
                $state,
                is_string($bindingCookie) ? $bindingCookie : null
            );

            $payloadJson = json_encode([
                'type' => 'SYSENG_OAUTH_SUCCESS',
                'provider' => $provider,
                'has_repo_scope' => $result['has_repo_scope'] ?? false,
            ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES);

            $originJson = json_encode($targetOrigin, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES);
            $redirectUrlJson = json_encode("{$frontendUrl}/?auth=success&provider={$provider}", JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES);

            $html = <<<HTML
<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>SysEng Academy</title>
</head>
<body style="background:#08090d;margin:0;">
    <script>
        (function() {
            var payload = {$payloadJson};
            var targetOrigin = {$originJson};
            var redirectUrl = {$redirectUrlJson};

            if (window.opener && !window.opener.closed) {
                try {
                    window.opener.postMessage(payload, targetOrigin);
                } catch(e) {}
                window.close();
            } else {
                window.location.replace(redirectUrl);
            }
        })();
    </script>
</body>
</html>
HTML;

            return response($html, 200, ['Content-Type' => 'text/html'])
                ->withCookie(AuthTokenService::makeAccessCookie($result['token'], $request))
                ->withCookie(AuthTokenService::makeRefreshCookie($result['refresh_token'], $request))
                ->withCookie($this->forgetBindingCookie($request));
        } catch (\Throwable $e) {
            Log::warning("OAuth callback error ({$provider}): {$e->getMessage()}");
            $errorMessage = $this->mapPublicErrorMessage($provider, $e);

            $errorJson = json_encode([
                'type' => 'SYSENG_OAUTH_ERROR',
                'provider' => $provider,
                'message' => $errorMessage,
            ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES);

            $originJson = json_encode($targetOrigin, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES);
            $loginErrorUrlJson = json_encode("{$frontendUrl}/auth/login?error=" . urlencode($errorMessage), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES);

            $html = <<<HTML
<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <title>Error de Autenticación</title>
</head>
<body style="background:#08090d;margin:0;">
    <script>
        (function() {
            var errorData = {$errorJson};
            var targetOrigin = {$originJson};
            var loginErrorUrl = {$loginErrorUrlJson};

            if (window.opener && !window.opener.closed) {
                try {
                    window.opener.postMessage(errorData, targetOrigin);
                } catch(e) {}
                window.close();
            } else {
                window.location.replace(loginErrorUrl);
            }
        })();
    </script>
</body>
</html>
HTML;

            return response($html, 400, ['Content-Type' => 'text/html'])
                ->withCookie($this->forgetBindingCookie($request));
        }
    }

    /**
     * Consulta el estado de las cuentas vinculadas del usuario actual.
     */
    public function status(Request $request): JsonResponse
    {
        $user = $request->user();
        $accounts = $user->socialAccounts;

        $github = $accounts->firstWhere('provider', 'github');
        $google = $accounts->firstWhere('provider', 'google');

        $githubSyncsCount = $user->appNotifications()->where('type', 'github_sync')->count();
        $recentSyncs = $user->appNotifications()
            ->where('type', 'github_sync')
            ->latest()
            ->limit(5)
            ->get()
            ->map(fn ($n) => [
                'title'      => $n->title,
                'created_at' => $n->created_at?->diffForHumans(),
                'repo_url'   => $n->data['repo_url'] ?? null,
                'commit_url' => $n->data['commit_url'] ?? null,
                'file_url'   => $n->data['file_url'] ?? null,
                'repo_name'  => $n->data['repo_name'] ?? null,
            ]);

        return response()->json([
            'google' => [
                'connected' => $google !== null,
                'nickname' => $google?->nickname,
                'avatar_url' => $google?->avatar_url,
            ],
            'github' => [
                'connected' => $github !== null,
                'nickname' => $github?->nickname,
                'avatar_url' => $github?->avatar_url,
                'has_repo_scope' => in_array('public_repo', $github?->scopes ?? [], true) || in_array('repo', $github?->scopes ?? [], true),
                'syncs_count' => $githubSyncsCount,
                'xp_earned' => $githubSyncsCount * 25,
                'recent_syncs' => $recentSyncs,
            ],
        ]);
    }

    /**
     * Desvincula un proveedor social.
     */
    public function disconnect(Request $request, string $provider): JsonResponse
    {
        $user = $request->user();

        $remainingSocials = $user->socialAccounts()->where('provider', '!=', $provider)->count();
        $hasPassword = !empty($user->password);

        if ($remainingSocials === 0 && !$hasPassword) {
            return response()->json([
                'message' => 'No puedes desvincular este método de acceso sin antes haber configurado una contraseña o vinculado otra cuenta.',
            ], 422);
        }

        $user->socialAccounts()->where('provider', $provider)->delete();

        return response()->json([
            'success' => true,
            'message' => "La cuenta de {$provider} ha sido desvinculada exitosamente.",
        ]);
    }

    private function mapPublicErrorMessage(string $provider, \Throwable $e): string
    {
        if ($e instanceof InvalidArgumentException) {
            return $e->getMessage();
        }

        $raw = $e->getMessage() ?: '';
        $providerLabel = ucfirst($provider);

        if (str_contains($raw, 'invalid_grant')) {
            return "La sesión de autorización con {$providerLabel} expiró o no es válida. Intenta nuevamente.";
        }
        if (str_contains($raw, 'access_denied')) {
            return "Has cancelado el inicio de sesión con {$providerLabel}.";
        }
        if (str_contains($raw, 'redirect_uri_mismatch')) {
            return 'La URL de retorno no coincide con la configurada en el proveedor.';
        }

        return "No se pudo completar la autenticación con {$providerLabel}. Inténtalo nuevamente.";
    }

    private function forgetBindingCookie(Request $request): \Symfony\Component\HttpFoundation\Cookie
    {
        return cookie(
            name: self::BINDING_COOKIE_NAME,
            value: '',
            minutes: -60,
            path: '/api/auth',
            domain: null,
            secure: AuthTokenService::shouldUseSecureCookie($request),
            httpOnly: true,
            raw: false,
            sameSite: 'lax'
        );
    }

    private function extractOrigin(string $url): ?string
    {
        $parts = parse_url(trim($url));
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return null;
        }

        $origin = $parts['scheme'] . '://' . $parts['host'];
        if (!empty($parts['port'])) {
            $origin .= ':' . $parts['port'];
        }

        return $origin;
    }
}
