<?php

namespace Modules\UserManagement\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Laravel\Sanctum\TransientToken;

/**
 * Persönliche API-Tokens, z. B. für das CLI. Ein Token hat nie mehr Rechte als sein Benutzer;
 * die Fähigkeiten (read/write) schränken zusätzlich ein.
 */
class ApiTokenController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        return response()->json(['data' => $request->user()->tokens()->latest()->get()->map(fn ($t) => [
            'id' => $t->id,
            'name' => $t->name,
            'abilities' => $t->abilities,
            'last_used_at' => $t->last_used_at?->toIso8601String(),
            'expires_at' => $t->expires_at?->toIso8601String(),
            'created_at' => $t->created_at?->toIso8601String(),
        ])]);
    }

    public function store(Request $request): JsonResponse
    {
        // Tokens nur aus einer Sitzung erstellen, nicht mit einem Token weitere Tokens erzeugen
        abort_if($request->user()->currentAccessToken() && ! $request->user()->currentAccessToken() instanceof TransientToken, 403, __('Tokens können nur in der Oberfläche angelegt werden.'));

        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'abilities' => ['required', 'array', 'min:1'],
            'abilities.*' => ['string', Rule::in(array_keys(config('portflow.token_abilities')))],
            'expires_in_days' => ['nullable', 'integer', 'min:1', 'max:730'],
        ]);

        $token = $request->user()->createToken(
            $data['name'],
            array_values(array_unique($data['abilities'])),
            isset($data['expires_in_days']) ? now()->addDays($data['expires_in_days']) : null,
        );
        activity('auth')->causedBy($request->user())->event('token_created')
            ->withProperties(['name' => $data['name'], 'abilities' => $data['abilities']])->log('API-Token angelegt');

        // Klartext nur dieses eine Mal
        return response()->json(['id' => $token->accessToken->id, 'token' => $token->plainTextToken], 201);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $deleted = $request->user()->tokens()->whereKey($id)->delete();
        abort_unless($deleted, 404);
        activity('auth')->causedBy($request->user())->event('token_revoked')->withProperties(['id' => $id])->log('API-Token widerrufen');

        return response()->json(null, 204);
    }
}
