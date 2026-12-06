<?php

namespace Modules\Unifi\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Modules\Unifi\Models\UnifiConsole;
use Modules\Unifi\Services\UnifiConnectionException;
use Modules\Unifi\Services\UnifiSync;
use Modules\Unifi\Services\UnifiSyncException;

/** Abgleich einer Konsole (Scheduler oder „Jetzt abgleichen“); Fehler stehen an der Konsole */
class SyncUnifiConsole implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 600;

    public int $tries = 1;

    public int $uniqueFor = 600;

    public function __construct(public UnifiConsole $console) {}

    public function uniqueId(): string
    {
        return $this->console->id;
    }

    public function handle(UnifiSync $sync): void
    {
        try {
            $sync->run($this->console);
        } catch (UnifiConnectionException|UnifiSyncException) {
            // bereits an der Konsole vermerkt (last_sync_status = failed)
        }
    }
}
