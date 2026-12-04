<?php

namespace Modules\Customers\Policies;

use App\Models\User;
use Modules\Customers\Models\Site;

class SitePolicy
{
    public function view(User $user, Site $site): bool
    {
        return $user->can('view', $site->customer);
    }

    public function update(User $user, Site $site): bool
    {
        return $user->can('manageSites', $site->customer);
    }

    public function delete(User $user, Site $site): bool
    {
        return $user->can('manageSites', $site->customer);
    }
}
