<?php

namespace Modules\Cybertools\Providers;

use App\Support\ModuleServiceProvider;
use Illuminate\Console\Scheduling\Schedule;
use Modules\Cybertools\Console\SyncCybertoolsCommand;
use Modules\Cybertools\Jobs\SyncCybertools;
use Modules\Cybertools\Services\CybertoolsClient;

class CybertoolsServiceProvider extends ModuleServiceProvider
{
    protected string $name = 'Cybertools';

    protected string $configKey = 'cybertools';

    protected array $commands = [SyncCybertoolsCommand::class];

    public function register(): void
    {
        parent::register();
        $this->app->bind(CybertoolsClient::class, fn () => CybertoolsClient::fromConfig());
    }

    public function boot(): void
    {
        parent::boot();

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            if (config('cybertools.enabled')) {
                $minutes = max(5, (int) config('cybertools.sync_every_minutes', 15));
                $schedule->job(new SyncCybertools)->cron("*/{$minutes} * * * *")->name('cybertools-sync')->withoutOverlapping(30);
            }
        });
    }
}
