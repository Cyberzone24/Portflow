<?php

namespace Modules\Network\Policies;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Modules\Customers\Models\Customer;
use Modules\UserManagement\Support\Permissions;

/**
 * Rechte für alle Netzwerkobjekte: Lesen, wer den Kunden sieht; Schreiben mit „network.write“,
 * solange der Kunde nicht archiviert ist.
 */
class NetworkObjectPolicy
{
    public static function canEdit(User $user, Customer $customer): bool
    {
        return $user->can(Permissions::NETWORK_WRITE) && $user->can('view', $customer) && ! $customer->isArchived();
    }

    public function view(User $user, Model $object): bool
    {
        return $user->can('view', $object->owningCustomer());
    }

    public function update(User $user, Model $object): bool
    {
        return self::canEdit($user, $object->owningCustomer());
    }

    public function delete(User $user, Model $object): bool
    {
        return self::canEdit($user, $object->owningCustomer());
    }
}
