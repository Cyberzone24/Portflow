<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * API-Tokens: lesende Anfragen brauchen „read“, ändernde „write“.
 * Sitzungen des Frontends (TransientToken) dürfen alles, was der Benutzer darf.
 */
class EnsureTokenAbility
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user && $user->currentAccessToken()) {
            $ability = $request->isMethodSafe() ? 'read' : 'write';
            abort_unless($user->tokenCan($ability), 403, __('Dem Token fehlt die Fähigkeit „:ability“.', ['ability' => $ability]));
        }

        return $next($request);
    }
}
