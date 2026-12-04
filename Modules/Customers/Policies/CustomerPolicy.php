<?php

namespace Modules\Customers\Policies;

use App\Models\User;
use Modules\Customers\Models\Customer;
use Modules\Customers\Services\CustomerDirectory;
use Modules\UserManagement\Support\Permissions;

class CustomerPolicy
{
    /** Sehen: alle Kunden („customers.view-all“) oder nur zugeordnete */
    public function view(User $user, Customer $customer): bool
    {
        return $user->seesAllCustomers()
            || $user->customers()->whereKey($customer->getKey())->exists();
    }

    /** Lokale Kunden nur, solange Cybertools nicht führend ist */
    public function create(User $user): bool
    {
        return $user->can(Permissions::CUSTOMERS_MANAGE) && CustomerDirectory::localCustomersAllowed();
    }

    public function update(User $user, Customer $customer): bool
    {
        return $user->can(Permissions::CUSTOMERS_MANAGE) && $this->view($user, $customer);
    }

    public function manageSites(User $user, Customer $customer): bool
    {
        return $user->can(Permissions::SITES_MANAGE) && $this->view($user, $customer) && ! $customer->isArchived();
    }
}
