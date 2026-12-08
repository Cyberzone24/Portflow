<?php

namespace Modules\Snmp\Providers;

use App\Support\ModuleServiceProvider;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Modules\Sensors\Services\SensorJobs;
use Modules\Snmp\Console\SnmpPollCommand;
use Modules\Snmp\Services\SnmpJobs;

class SnmpServiceProvider extends ModuleServiceProvider
{
    protected string $name = 'Snmp';

    protected string $configKey = 'snmp';

    protected array $commands = [SnmpPollCommand::class];

    public function boot(): void
    {
        parent::boot();
        SensorJobs::register(SnmpJobs::TYPE, SnmpJobs::class);

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->call(fn () => Artisan::call('snmp:poll', ['--due' => true]))->everyFiveMinutes()->name('snmp-poll')->withoutOverlapping(10);
        });
    }
}
