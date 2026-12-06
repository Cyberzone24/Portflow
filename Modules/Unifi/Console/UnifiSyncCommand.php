<?php

namespace Modules\Unifi\Console;

use Illuminate\Console\Command;
use Modules\Unifi\Models\UnifiConsole;
use Modules\Unifi\Services\UnifiConnectionException;
use Modules\Unifi\Services\UnifiSync;
use Modules\Unifi\Services\UnifiSyncException;

class UnifiSyncCommand extends Command
{
    protected $signature = 'unifi:sync {console? : ID oder Name der Konsole; ohne Angabe alle mit aktivem Abgleich}';

    protected $description = 'UniFi-Konsolen abgleichen (Geräte, Ports, VLANs, LLDP, Clients als Ist-Daten)';

    public function handle(UnifiSync $sync): int
    {
        $wanted = $this->argument('console');
        $consoles = $wanted
            ? UnifiConsole::query()->where('id', $wanted)->orWhere('name', $wanted)->get()
            : UnifiConsole::query()->where('sync_enabled', true)->get();
        if ($consoles->isEmpty()) {
            $this->error($wanted ? "Konsole „{$wanted}“ nicht gefunden." : 'Keine Konsole mit aktivem Abgleich.');

            return self::FAILURE;
        }

        $failed = 0;
        foreach ($consoles as $console) {
            try {
                $stats = $sync->run($console);
                $this->info("{$console->name}: ".collect($stats)->map(fn ($v, $k) => "{$k}={$v}")->implode(' '));
                if ($console->last_sync_error) {
                    $this->warn($console->last_sync_error);
                }
            } catch (UnifiConnectionException|UnifiSyncException $e) {
                $failed++;
                $this->error("{$console->name}: {$e->getMessage()}");
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
