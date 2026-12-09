<?php

namespace Modules\UserManagement\Http\Resources;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Customers\Models\Customer;

/** Angemeldeter Benutzer mit Rollen und Rechten (für die Oberfläche) */
/** @mixin User */
class CurrentUserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'username' => $this->username,
            'name' => $this->name,
            'email' => $this->email,
            'is_ldap' => $this->isLdapUser(),
            'preferences' => $this->resource->preferences(),
            'roles' => $this->getRoleNames()->values(),
            'permissions' => $this->getAllPermissions()->pluck('name')->sort()->values(),
            // Für die Oberfläche: darf lokale Kunden anlegen (nur ohne Cybertools-Anbindung)
            'can_create_customers' => $this->resource->can('create', Customer::class),
        ];
    }
}
