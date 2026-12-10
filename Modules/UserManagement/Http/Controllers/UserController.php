<?php

namespace Modules\UserManagement\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;
use Modules\Customers\Models\Customer;
use Modules\UserManagement\Http\Resources\UserResource;
use Modules\UserManagement\Support\Permissions;

/**
 * Benutzerverwaltung: Rollen, Sperre, Notfall-Login und Kundenzuordnung.
 * FreeIPA-Konten kommen aus dem Verzeichnis (Name, Mail, Passwort dort pflegen); lokale Konten sind für den
 * Notfall oder Installationen ohne FreeIPA gedacht.
 */
class UserController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize(Permissions::USERS_MANAGE);

        return UserResource::collection(User::query()->with(['roles', 'customers'])->orderBy('name')->get())
            ->additional(['meta' => [
                // Auswahl für die Kundenzuordnung
                'customers' => Customer::query()->whereNull('archived_at')->orderBy('name')
                    ->get(['id', 'customer_number', 'name'])->map(fn ($c) => ['id' => $c->id, 'customer_number' => $c->customer_number, 'name' => $c->name]),
            ]]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorize(Permissions::USERS_MANAGE);

        $data = $request->validate([
            'username' => ['required', 'regex:/^[A-Za-z0-9._-]{2,64}$/', Rule::unique('users', 'username')],
            'name' => ['required', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255', Rule::unique('users', 'email')],
            'password' => $this->passwordRule(true),
            'roles' => ['sometimes', 'array'],
            'roles.*' => ['string', Rule::exists('roles', 'name')],
            'customer_ids' => ['sometimes', 'array'],
            'customer_ids.*' => ['string', Rule::exists('customers', 'id')],
        ]);

        $user = User::query()->create([
            'username' => $data['username'], 'name' => $data['name'], 'email' => $data['email'] ?? null,
            'password' => $data['password'], 'is_active' => true,
        ]);
        $user->syncRoles($data['roles'] ?? [Permissions::ROLE_READER]);
        $user->customers()->sync($data['customer_ids'] ?? []);
        activity('users')->causedBy($request->user())->performedOn($user)->event('created')
            ->withProperties(['roles' => $user->getRoleNames(), 'local' => true])->log(__('Lokales Konto angelegt'));

        return (new UserResource($user->fresh(['roles', 'customers'])))->response()->setStatusCode(201);
    }

    public function update(Request $request, User $user): UserResource
    {
        $this->authorize(Permissions::USERS_MANAGE);

        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'email' => ['sometimes', 'nullable', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            // Lokales Passwort: für lokale Konten und FreeIPA-Konten mit Notfall-Login
            'password' => $this->passwordRule(false),
            'is_active' => ['sometimes', 'boolean'],
            'is_local_login_allowed' => ['sometimes', 'boolean'],
            'roles' => ['sometimes', 'array'],
            'roles.*' => ['string', Rule::exists('roles', 'name')],
            'customer_ids' => ['sometimes', 'array'],
            'customer_ids.*' => ['string', Rule::exists('customers', 'id')],
        ]);

        // Stammdaten von FreeIPA-Konten kommen aus dem Verzeichnis
        abort_if($user->isLdapUser() && (array_key_exists('name', $data) || array_key_exists('email', $data)), 422,
            __('Name und Mail dieses Kontos werden in FreeIPA gepflegt.'));

        // Sich selbst nicht aussperren
        if ($user->is($request->user())) {
            abort_if(($data['is_active'] ?? true) === false, 422, __('Das eigene Konto kann nicht gesperrt werden.'));
            abort_if(isset($data['roles']) && ! in_array(Permissions::ROLE_ADMIN, $data['roles'], true) && $user->hasRole(Permissions::ROLE_ADMIN), 422, __('Die eigene Administrator-Rolle kann nicht entzogen werden.'));
        }

        $user->fill(collect($data)->only(['name', 'email', 'password', 'is_active', 'is_local_login_allowed'])->all())->save();
        if (isset($data['roles'])) {
            $user->syncRoles($data['roles']);
        }
        if (isset($data['customer_ids'])) {
            $user->customers()->sync(Customer::query()->whereIn('id', $data['customer_ids'])->pluck('id'));
        }
        if (($data['is_active'] ?? true) === false) {
            // Gesperrt: API-Tokens sofort ungültig (Sitzungen blockiert die Middleware „active“)
            $user->tokens()->delete();
        }
        activity('users')->causedBy($request->user())->performedOn($user)->event('updated')
            ->withProperties(collect($data)->only(['roles', 'customer_ids'])->put('password_set', isset($data['password']))->all())
            ->log(__('Benutzer geändert'));

        return new UserResource($user->fresh(['roles', 'customers']));
    }

    protected function passwordRule(bool $required): array
    {
        return [$required ? 'required' : 'sometimes', 'string', 'min:'.config('portflow.password_min', 12), 'max:1024'];
    }
}
