<?php

namespace Modules\UserManagement\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Auth\Events\Failed;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Modules\UserManagement\Http\Resources\CurrentUserResource;
use Modules\UserManagement\Services\LdapAuthenticator;

/**
 * Anmeldung des Frontends (Sitzung). Ablauf wie in Cybertools:
 * - LDAP-Benutzer: Passwort per LDAP-Bind; lokales Passwort nur, wenn ausdrücklich erlaubt (Notfall).
 * - Lokale Benutzer: Passwort aus der Datenbank.
 * - Unbekannt: erster Login eines FreeIPA-Mitarbeiters → Import.
 */
class SpaLoginController extends Controller
{
    public function __construct(protected LdapAuthenticator $ldap) {}

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'login' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string', 'max:1024'],
            'remember' => ['sometimes', 'boolean'],
        ]);
        $login = trim($data['login']);

        $throttleKey = Str::lower($login).'|'.$request->ip();
        $maxAttempts = (int) config('usermanagement.login.max_attempts', 5);
        if (RateLimiter::tooManyAttempts($throttleKey, $maxAttempts)) {
            return response()->json([
                'message' => __('Zu viele Anmeldeversuche. Bitte in :seconds Sekunden erneut versuchen.', ['seconds' => RateLimiter::availableIn($throttleKey)]),
            ], 429);
        }

        $user = $this->authenticate($login, $data['password']);
        if (! $user) {
            RateLimiter::hit($throttleKey, (int) config('usermanagement.login.decay_seconds', 60));
            activity('auth')->event('login_failed')->withProperties(['login' => $login, 'ip' => $request->ip()])->log(__('Fehlgeschlagene Anmeldung'));
            // Ereignis für Benachrichtigungen an den Kontoinhaber (falls das Konto existiert)
            event(new Failed('web', User::query()->where('username', $login)->orWhere('email', $login)->first(), ['login' => $login, 'ip' => $request->ip()]));
            // eine Zeile je Fehlversuch mit IP (für fail2ban)
            Log::warning('Portflow login failed for '.preg_replace('/[^\w@.\-]/', '_', mb_substr($login, 0, 60)).' from '.$request->ip());

            return response()->json(['message' => __('Ungültige Zugangsdaten.')], 401);
        }

        RateLimiter::clear($throttleKey);
        Auth::guard('web')->login($user, (bool) ($data['remember'] ?? false));
        $request->session()->regenerate();
        $user->forceFill(['last_login_at' => now()])->saveQuietly();
        activity('auth')->causedBy($user)->event('login')->withProperties(['ip' => $request->ip()])->log('Anmeldung');

        return response()->json(['user' => new CurrentUserResource($user)]);
    }

    public function logout(Request $request): JsonResponse
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['message' => __('Abgemeldet.')]);
    }

    protected function authenticate(string $login, string $password): ?User
    {
        $user = User::query()
            ->where(fn ($q) => $q->where('username', $login)->orWhere('email', $login))
            ->first();
        $ldapOn = LdapAuthenticator::enabled();

        if (! $user) {
            if (! $ldapOn) {
                return null;
            }
            $user = $this->ldap->attemptAndImport($login, $password);

            return $user?->is_active ? $user : null;
        }

        if (! $user->is_active) {
            return null;
        }

        if ($user->isLdapUser()) {
            if ($ldapOn && $this->ldap->attempt($user, $password)) {
                return $user->fresh()->is_active ? $user->fresh() : null;
            }

            // Notfall: lokales Passwort nur, wenn für dieses Konto erlaubt
            return $user->is_local_login_allowed && Hash::check($password, $user->password) ? $user : null;
        }

        return Hash::check($password, $user->password) ? $user : null;
    }
}
