<?php

namespace Modules\Unifi\Providers;

use App\Support\ModuleServiceProvider;
use Illuminate\Console\Scheduling\Schedule;
use Modules\Unifi\Console\UnifiProbeCommand;
use Modules\Unifi\Console\UnifiSyncCommand;
use Modules\Unifi\Jobs\SyncUnifiConsole;
use Modules\Unifi\Models\UnifiConsole;

class UnifiServiceProvider extends ModuleServiceProvider
{
    protected string $name = 'Unifi';

    protected string $configKey = 'unifi';

    protected array $commands = [UnifiProbeCommand::class, UnifiSyncCommand::class];

    public function boot(): void
    {
        parent::boot();

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $minutes = (int) config('unifi.sync_every_minutes', 30);
            if ($minutes > 0) {
                $schedule->call(function () {
                    UnifiConsole::query()->where('sync_enabled', true)->each(fn (UnifiConsole $c) => SyncUnifiConsole::dispatch($c));
                })->cron('*/'.max(5, min(59, $minutes)).' * * * *')->name('unifi-sync')->withoutOverlapping(30);
            }
        });
    }
}
