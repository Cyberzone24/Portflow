<?php

namespace Modules\UserManagement\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Support\Labels;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Modules\UserManagement\Support\Permissions;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Rollen. Die Standardrollen (Administrator, Techniker, Leser) sind fest und werden bei jeder Migration
 * neu gesetzt; eigene Rollen können frei zusammengestellt werden.
 */
class RoleController extends Controller
{
    public function index(): array
    {
        $this->authorize(Permissions::USERS_MANAGE);

        return [
            'data' => Role::query()->with('permissions')->orderBy('name')->get()->map(fn (Role $r) => $this->row($r))->values(),
            'meta' => ['permissions' => Labels::tr(Permissions::ALL)],
        ];
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorize(Permissions::USERS_MANAGE);
        $data = $request->validate($this->rules());

        $role = Role::create(['name' => $data['name'], 'guard_name' => 'web']);
        $role->syncPermissions($data['permissions'] ?? []);
        $this->log($request, $role, 'created', __('Rolle angelegt'));

        return response()->json(['data' => $this->row($role->fresh('permissions'))], 201);
    }

    public function update(Request $request, string $name): array
    {
        $this->authorize(Permissions::USERS_MANAGE);
        $role = $this->custom($name);
        $data = $request->validate($this->rules($role));

        $role->fill(['name' => $data['name']])->save();
        $role->syncPermissions($data['permissions'] ?? []);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->log($request, $role, 'updated', __('Rolle geändert'));

        return ['data' => $this->row($role->fresh('permissions'))];
    }

    public function destroy(Request $request, string $name): JsonResponse
    {
        $this->authorize(Permissions::USERS_MANAGE);
        $role = $this->custom($name);
        abort_if($this->usersCount($role) > 0, 422, __('Die Rolle ist noch Benutzern zugeordnet.'));

        $this->log($request, $role, 'deleted', __('Rolle gelöscht'));
        $role->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return response()->json(null, 204);
    }

    protected function rules(?Role $role = null): array
    {
        return [
            'name' => ['required', 'string', 'min:2', 'max:40', 'regex:/^[\pL\pN ._-]+$/u',
                Rule::unique('roles', 'name')->where('guard_name', 'web')->ignore($role?->id)],
            'permissions' => ['sometimes', 'array'],
            'permissions.*' => ['string', Rule::in(array_keys(Permissions::ALL))],
        ];
    }

    protected function custom(string $name): Role
    {
        $role = Role::query()->where('name', $name)->where('guard_name', 'web')->firstOrFail();
        abort_if(array_key_exists($role->name, Permissions::ROLES), 422, __('Standardrollen können nicht geändert werden.'));

        return $role;
    }

    protected function row(Role $role): array
    {
        return [
            'name' => $role->name,
            'permissions' => $role->permissions->pluck('name')->values(),
            'is_default' => array_key_exists($role->name, Permissions::ROLES),
            'users_count' => $this->usersCount($role),
        ];
    }

    /** Zuordnungen direkt aus der Pivot-Tabelle (Role::users() braucht den Guard des Modells) */
    protected function usersCount(Role $role): int
    {
        return DB::table(config('permission.table_names.model_has_roles'))->where('role_id', $role->id)->count();
    }

    protected function log(Request $request, Role $role, string $event, string $text): void
    {
        activity('users')->causedBy($request->user())->event($event)
            ->withProperties(['role' => $role->name, 'permissions' => $role->permissions->pluck('name')->values()])->log($text);
    }
}
