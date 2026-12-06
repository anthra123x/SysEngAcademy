<?php

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withCommands([
        \App\Modules\Performance\Commands\SimulateTrafficCommand::class,
    ])
    ->withMiddleware(function (Middleware $middleware): void {
        // Solo confía en subredes privadas de balanceadores/proxies internos o IPs declaradas en TRUSTED_PROXIES
        $configuredProxies = trim((string) env('TRUSTED_PROXIES', ''));
        $trustedProxies = $configuredProxies !== ''
            ? array_values(array_filter(array_map('trim', explode(',', $configuredProxies)), fn ($ip) => $ip !== '*'))
            : ['127.0.0.1', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16'];

        $middleware->trustProxies(
            at: $trustedProxies,
            headers: Request::HEADER_X_FORWARDED_FOR
                | Request::HEADER_X_FORWARDED_HOST
                | Request::HEADER_X_FORWARDED_PORT
                | Request::HEADER_X_FORWARDED_PROTO
        );

        // API pura: sin ruta web "login". Los invitados no autenticados
        // lanzan AuthenticationException (401 JSON).
        $middleware->redirectGuestsTo(
            fn (): never => throw new AuthenticationException('No autenticado.'),
        );

        $middleware->alias([
            'teacher.admin' => \App\Http\Middleware\EnsureTeacherOrAdmin::class,
        ]);

        $middleware->api(prepend: [
            \App\Http\Middleware\EnforceCookieCsrfOrigin::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        $exceptions->render(function (NotFoundHttpException $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'message' => 'Recurso o endpoint no encontrado.',
                ], 404);
            }
        });

        $exceptions->render(function (MethodNotAllowedHttpException $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'message' => 'Método HTTP no permitido para esta ruta.',
                ], 405);
            }
        });

        $exceptions->render(function (ThrottleRequestsException $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'message' => 'Demasiadas solicitudes. Intenta de nuevo en unos segundos.',
                ], 429, $e->getHeaders());
            }
        });

        $exceptions->render(function (AccessDeniedHttpException|AuthorizationException $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'message' => 'No tienes permisos para realizar esta acción.',
                ], 403);
            }
        });
    })->create();
