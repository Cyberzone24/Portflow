<?php

namespace Modules\UserManagement\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Eigenes Konto: Einstellungen der Oberfläche und Passwort lokaler Konten */
class AccountController extends Controller
{
    public const THEMES = ['dark', 'light', 'system'];

    public function preferences(Request $request): JsonResponse
    {
        $data = $request->validate([
            'theme' => ['sometimes', Rule::in(self::THEMES)],
            'timezone' => ['sometimes', 'nullable', 'timezone:all'],
            'columns' => ['sometimes', 'array', 'max:50'],
            'expert' => ['sometimes', 'boolean'],
        ]);
        // Spaltenauswahl: {tabelle: [spalte, …]}; null setzt die Tabelle auf den Standard zurück. cf:… = eigenes Feld (#59)
        foreach ($data['columns'] ?? [] as $table => $columns) {
            $ok = preg_match('/^[a-z0-9-]{1,40}$/', (string) $table)
                && ($columns === null || (is_array($columns) && array_is_list($columns) && count($columns) <= 40
                    && collect($columns)->every(fn ($c) => is_string($c) && preg_match('/^(cf:)?[a-z0-9_]{1,50}$/', $c))));
            if (! $ok) {
                throw ValidationException::withMessages(['columns' => 'Ungültige Spaltenauswahl.']);
            }
        }

        $user = $request->user();
        $prefs = $user->preferences();
        if (array_key_exists('theme', $data)) {
            $prefs['theme'] = $data['theme'];
        }
        if (array_key_exists('timezone', $data)) {
            $prefs['timezone'] = $data['timezone'];
        }
        if (array_key_exists('expert', $data)) {
            $prefs['expert'] = (bool) $data['expert']; // Expertenmodus (#39): IDs, Quellen, Rohdaten
        }
        foreach ($data['columns'] ?? [] as $table => $columns) {
            if ($columns === null) {
                unset($prefs['columns'][$table]);
            } else {
                $prefs['columns'][$table] = array_values(array_unique($columns));
            }
        }
        $user->forceFill(['preferences' => $prefs])->saveQuietly();

        return response()->json(['data' => $user->preferences()]);
    }

    public function password(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_if($user->isLdapUser(), 422, 'Das Passwort dieses Kontos wird in FreeIPA geändert.');

        $data = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'min:'.config('portflow.password_min', 12), 'max:1024', 'confirmed', 'different:current_password'],
        ]);
        if (! $user->password || ! Hash::check($data['current_password'], $user->password)) {
            throw ValidationException::withMessages(['current_password' => 'Das aktuelle Passwort stimmt nicht.']);
        }
        $user->forceFill(['password' => $data['password']])->save();
        activity('auth')->causedBy($user)->performedOn($user)->event('password_changed')->log('Passwort geändert');

        return response()->json(['message' => 'Passwort geändert.']);
    }
}
