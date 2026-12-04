<?php

namespace Modules\UserManagement\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;
use Modules\Customers\Models\Customer;
use Modules\UserManagement\Http\Resources\UserResource;
use Modules\UserManagement\Support\Permissions;
use Spatie\Permission\Models\Role;

/** Benutzerverwaltung: Rollen, Sperre, Notfall-Login und Kundenzuordnung */
class UserController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize(Permissions::USERS_MANAGE);

        return UserResource::collection(User::query()->with(['roles', 'customers'])->orderBy('name')->get());
    }

    public function roles(): array
    {
        $this->authorize(Permissions::USERS_MANAGE);

        return ['data' => Role::query()->with('permissions')->orderBy('name')->get()->map(fn ($r) => [
            'name' => $r->name, 'permissions' => $r->permissions->pluck('name')->values(),
        ])];
    }

    public function update(Request $request, User $user): UserResource
    {
        $this->authorize(Permissions::USERS_MANAGE);

        $data = $request->validate([
            'is_active' => ['sometimes', 'boolean'],
            'is_local_login_allowed' => ['sometimes', 'boolean'],
            'roles' => ['sometimes', 'array'],
            'roles.*' => ['string', Rule::exists('roles', 'name')],
            'customer_ids' => ['sometimes', 'array'],
            'customer_ids.*' => ['string', Rule::exists('customers', 'id')],
        ]);

        // Sich selbst nicht aussperren
        if ($user->is($request->user())) {
            abort_if(($data['is_active'] ?? true) === false, 422, 'Das eigene Konto kann nicht gesperrt werden.');
            abort_if(isset($data['roles']) && ! in_array(Permissions::ROLE_ADMIN, $data['roles'], true) && $user->hasRole(Permissions::ROLE_ADMIN), 422, 'Die eigene Administrator-Rolle kann nicht entzogen werden.');
        }

        $user->fill(collect($data)->only(['is_active', 'is_local_login_allowed'])->all())->save();
        if (isset($data['roles'])) {
            $user->syncRoles($data['roles']);
        }
        if (isset($data['customer_ids'])) {
            $user->customers()->sync(Customer::query()->whereIn('id', $data['customer_ids'])->pluck('id'));
        }
        activity('users')->causedBy($request->user())->performedOn($user)->event('updated')
            ->withProperties(collect($data)->only(['roles', 'customer_ids'])->all())->log('Benutzer geändert');

        return new UserResource($user->fresh(['roles', 'customers']));
    }
}
