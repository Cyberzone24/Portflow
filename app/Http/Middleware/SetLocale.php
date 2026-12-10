<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sprache der Antwort (#11) aus Accept-Language. Die Oberfläche schickt die im Konto gewählte Sprache mit;
 * ohne Angabe gilt die Standardsprache (APP_LOCALE).
 */
class SetLocale
{
    public const LOCALES = ['de' => 'Deutsch', 'en' => 'English'];

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->headers->has('Accept-Language')) {
            $default = config('app.locale');
            $supported = array_keys(self::LOCALES);
            usort($supported, fn ($a, $b) => ($b === $default) <=> ($a === $default));
            app()->setLocale($request->getPreferredLanguage($supported) ?? $default);
        }

        return $next($request);
    }
}
