<?php

namespace Modules\Security\Providers;

use App\Models\User;
use App\Support\ModuleServiceProvider;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Modules\Customers\Models\Customer;
use Modules\Network\Events\NetworkObserved;
use Modules\Security\Console\SecurityCheckCommand;
use Modules\Security\Jobs\RunSecurityChecks;
use Modules\Security\Models\CheckRun;
use Modules\Security\Services\RuleRegistry;
use Modules\UserManagement\Support\Permissions;

class SecurityServiceProvider extends ModuleServiceProvider
{
    protected string $name = 'Security';

    protected string $configKey = 'security';

    protected array $commands = [SecurityCheckCommand::class];

    public function register(): void
    {
        parent::register();
        $this->app->singleton(RuleRegistry::class);
    }

    public function boot(): void
    {
        parent::boot();

        // Befunde bewerten, Regeln schalten, Prüfung auslösen
        Gate::define('manageSecurity', fn (User $user, Customer $customer) => $user->can(Permissions::SECURITY_MANAGE) && $user->can('view', $customer) && ! $customer->isArchived());

        Event::listen(NetworkObserved::class, function (NetworkObserved $event) {
            if (config('security.check_after_sync') && ($customer = Customer::find($event->customerId))) {
                RunSecurityChecks::dispatch($customer, 'sync');
            }
        });

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            if ($at = config('security.nightly_at')) {
                $schedule->call(function () {
                    Customer::query()->whereNull('archived_at')->each(fn (Customer $c) => RunSecurityChecks::dispatch($c, 'schedule'));
                    CheckRun::query()->where('started_at', '<', now()->subDays((int) config('security.run_retention_days', 180)))->delete();
                })->dailyAt($at)->name('security-check')->withoutOverlapping(60);
            }
        });
    }
}
