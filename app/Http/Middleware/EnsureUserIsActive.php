<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Gesperrte Benutzer verlieren sofort den Zugriff, auch mit bestehender Sitzung oder Token */
class EnsureUserIsActive
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_if($request->user() && ! $request->user()->is_active, 401, __('Konto gesperrt.'));

        return $next($request);
    }
}
