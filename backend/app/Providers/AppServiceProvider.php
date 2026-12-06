<?php

namespace App\Providers;

use App\Auth\JwtGuard;
use App\Support\DatabaseSafetyGuard;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        if ($this->app->environment('testing')) {
            DatabaseSafetyGuard::assertSafeForNonProduction('testing', 'boot');
        }

        if ($this->app->runningInConsole()) {
            Event::listen(CommandStarting::class, function (CommandStarting $event): void {
                $protectedCommands = [
                    'migrate:fresh',
                    'migrate:reset',
                    'migrate:rollback',
                    'db:wipe',
                    'db:seed',
                    'test',
                ];

                if (in_array($event->command, $protectedCommands, true)) {
                    DatabaseSafetyGuard::assertSafeForNonProduction(
                        (string) $this->app->environment(),
                        "artisan {$event->command}"
                    );
                }
            });
        }

        // Guard stateless JWT: verifica firma sin tocar la BD y resuelve
        // el usuario con cache-aside. Se usa con prioridad sobre Sanctum
        // en rutas protegidas (auth:jwt,sanctum).
        Auth::extend('jwt', function ($app) {
            return new JwtGuard(
                $app['auth']->createUserProvider(config('auth.guards.jwt.provider')),
                $app['request'],
            );
        });

        RateLimiter::for('auth-login', function (Request $request) {
            $email = strtolower(trim((string) $request->input('email', '')));
            $ip = (string) $request->ip();

            return [
                Limit::perMinute(10)->by("login:{$email}|{$ip}"),
                Limit::perMinute(25)->by("login-ip:{$ip}"),
            ];
        });

        RateLimiter::for('api-user', function (Request $request) {
            $user = $request->user('jwt') ?: $request->user('sanctum') ?: $request->user();
            $key = $user ? 'user:' . $user->getKey() : 'ip:' . $request->ip();

            return Limit::perMinute(120)->by($key);
        });
    }
}
