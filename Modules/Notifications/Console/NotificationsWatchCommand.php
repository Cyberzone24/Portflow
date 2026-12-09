<?php

namespace Modules\Notifications\Console;

use Illuminate\Console\Command;
use Modules\Customers\Models\Customer;
use Modules\Notifications\Services\Watcher;

class NotificationsWatchCommand extends Command
{
    protected $signature = 'notifications:watch {--drift : zusätzlich Abweichungen aller Kunden prüfen}';

    protected $description = 'Zustandswechsel prüfen und Benachrichtigungen versenden (läuft alle 5 Minuten)';

    public function handle(Watcher $watcher): int
    {
        $stats = $watcher->run();
        if ($this->option('drift')) {
            $stats['drift'] = 0;
            Customer::query()->whereNull('archived_at')->each(function (Customer $c) use ($watcher, &$stats) {
                $stats['drift'] += $watcher->drift($c);
            });
        }
        $this->line(collect($stats)->map(fn ($n, $k) => "{$k}: {$n}")->implode(', '));

        return self::SUCCESS;
    }
}
