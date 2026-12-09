<?php

namespace Modules\UserManagement\Http\Resources;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin User */
class UserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'username' => $this->username,
            'name' => $this->name,
            'email' => $this->email,
            'is_active' => $this->is_active,
            'is_ldap' => $this->isLdapUser(),
            'is_local_login_allowed' => $this->is_local_login_allowed,
            'last_login_at' => $this->last_login_at?->toIso8601String(),
            'roles' => $this->getRoleNames()->values(),
            'customers' => $this->whenLoaded('customers', fn () => $this->customers->map(fn ($c) => [
                'id' => $c->id, 'customer_number' => $c->customer_number, 'name' => $c->name,
            ])->values()),
        ];
    }
}
