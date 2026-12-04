<?php

namespace Modules\Customers\Providers;

use App\Support\ModuleServiceProvider;
use Illuminate\Support\Facades\Gate;
use Modules\Customers\Models\Customer;
use Modules\Customers\Models\Site;
use Modules\Customers\Policies\CustomerPolicy;
use Modules\Customers\Policies\SitePolicy;

class CustomersServiceProvider extends ModuleServiceProvider
{
    protected string $name = 'Customers';

    protected string $configKey = 'customers';

    public function boot(): void
    {
        parent::boot();
        Gate::policy(Customer::class, CustomerPolicy::class);
        Gate::policy(Site::class, SitePolicy::class);
    }
}
