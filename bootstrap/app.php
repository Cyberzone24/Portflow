<?php

use App\Http\Middleware\EnsureTokenAbility;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\SetLocale;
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
        // Sprache der Antworten (#11)
        $middleware->append(SetLocale::class);
        // Keine Weiterleitung auf eine (nicht vorhandene) Login-Route: API antwortet mit 401, sonst zur SPA-Anmeldung
        $middleware->redirectGuestsTo(fn ($request) => $request->is('api/*') ? null : '/login');
        $middleware->alias([
            'active' => EnsureUserIsActive::class,
            'token.ability' => EnsureTokenAbility::class,
        ]);
        // Präfix und Suffix von Portgruppen enthalten bewusst Leerzeichen („Port “ → „Port 1“)
        $middleware->trimStrings(except: ['port_groups.*.prefix', 'port_groups.*.suffix']);
        // Hinter Reverse-Proxy (Caddy/Traefik) die echte Client-IP verwenden
        $middleware->trustProxies(at: env('TRUSTED_PROXIES', '*') === '*' ? '*' : explode(',', (string) env('TRUSTED_PROXIES')));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // API antwortet immer mit JSON
        $exceptions->shouldRenderJsonWhen(fn ($request) => $request->is('api/*', 'login-spa', 'logout-spa') || $request->expectsJson());
    })->create();
