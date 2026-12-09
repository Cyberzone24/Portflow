<?php

namespace Modules\Sensors\Providers;

use App\Models\User;
use App\Support\ModuleServiceProvider;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Gate;
use Modules\Customers\Models\Customer;
use Modules\Sensors\Console\LocalSensorCommand;
use Modules\Sensors\Services\SensorJobs;
use Modules\UserManagement\Support\Permissions;

class SensorsServiceProvider extends ModuleServiceProvider
{
    protected string $name = 'Sensors';

    protected string $configKey = 'sensors';

    protected array $commands = [LocalSensorCommand::class];

    public function boot(): void
    {
        parent::boot();

        // Sensoren einrichten, Scan-Richtlinien setzen, Scans beauftragen
        Gate::define('manageSensors', fn (User $user, Customer $customer) => $user->can(Permissions::SECURITY_MANAGE) && $user->can('view', $customer) && ! $customer->isArchived());

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->call(function () {
                app(SensorJobs::class)->expire();   // Löschen alter Ergebnisse: portflow:cleanup
            })->everyFifteenMinutes()->name('sensor-maintenance')->withoutOverlapping(10);
        });
    }
}
