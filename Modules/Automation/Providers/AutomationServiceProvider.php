<?php

namespace Modules\Automation\Providers;

use App\Support\ModuleServiceProvider;
use Illuminate\Console\Scheduling\Schedule;
use Modules\Automation\Services\AutomationBatches;
use Modules\Automation\Services\AutomationJobs;
use Modules\Automation\Services\ConfigBackups;
use Modules\Sensors\Services\SensorJobs;

class AutomationServiceProvider extends ModuleServiceProvider
{
    protected string $name = 'Automation';

    protected string $configKey = 'automation';

    public function boot(): void
    {
        parent::boot();
        SensorJobs::register(AutomationJobs::TYPE, AutomationJobs::class);
        SensorJobs::register(ConfigBackups::TYPE, ConfigBackups::class);

        // Nächtliche Konfigurationssicherung (#53)
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            if ($at = config('automation.backup.at')) {
                $schedule->call(fn () => app(ConfigBackups::class)->queueDue())->dailyAt($at)->name('config-backup')->withoutOverlapping(60);
            }
            // Rollouts weiterschalten, falls ein Job ohne Ergebnis endete oder ein Gerät gesperrt war (#21)
            $schedule->call(fn () => app(AutomationBatches::class)->tick())->everyMinute()->name('automation-batches')->withoutOverlapping(10);
        });
    }
}
