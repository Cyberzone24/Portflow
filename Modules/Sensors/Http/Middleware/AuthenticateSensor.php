<?php

namespace Modules\Sensors\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Modules\Sensors\Models\Sensor;
use Symfony\Component\HttpFoundation\Response;

/** Maschinen-API der Sensoren: Bearer-Token (pfs_…), gesperrte Sensoren sofort ausgeschlossen */
class AuthenticateSensor
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = (string) $request->bearerToken();
        $sensor = str_starts_with($token, Sensor::TOKEN_PREFIX)
            ? Sensor::query()->where('token_hash', Sensor::hash($token))->whereNull('revoked_at')->first()
            : null;
        abort_unless($sensor, 401, __('Sensor-Token ungültig oder gesperrt.'));

        $sensor->forceFill(['last_seen_at' => now(), 'last_ip' => $request->ip()])->saveQuietly();
        $request->attributes->set('sensor', $sensor);

        return $next($request);
    }
}
