<?php

namespace Modules\Cybertools\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Modules\Cybertools\Services\CybertoolsSync;

/** Abgleich als Queue-Job (Scheduler alle 15 Minuten oder „Jetzt abgleichen“ in der Oberfläche) */
class SyncCybertools implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 900;

    public int $tries = 1;

    public int $uniqueFor = 900;

    public function __construct(public bool $full = false) {}

    public function handle(CybertoolsSync $sync): void
    {
        if (config('cybertools.enabled')) {
            $sync->run($this->full);
        }
    }
}
