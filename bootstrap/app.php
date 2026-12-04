<?php

use App\Http\Middleware\EnsureTokenAbility;
use App\Http\Middleware\EnsureUserIsActive;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Frontend (gleiche Domain) meldet sich per Sitzung an, CLI und Fremdsysteme per Token
        $middleware->statefulApi();
        $middleware->alias([
            'active' => EnsureUserIsActive::class,
            'token.ability' => EnsureTokenAbility::class,
        ]);
        // Hinter Reverse-Proxy (Caddy/Traefik) die echte Client-IP verwenden
        $middleware->trustProxies(at: env('TRUSTED_PROXIES', '*') === '*' ? '*' : explode(',', (string) env('TRUSTED_PROXIES')));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // API antwortet immer mit JSON
        $exceptions->shouldRenderJsonWhen(fn ($request) => $request->is('api/*', 'login-spa', 'logout-spa') || $request->expectsJson());
    })->create();
