<?php

namespace Modules\Notifications\Console;

use App\Models\User;
use Illuminate\Console\Command;
use Modules\Notifications\Services\DailySummary;

class NotificationsDailyCommand extends Command
{
    protected $signature = 'notifications:daily {--user= : nur an diesen Benutzer (Benutzername), auch ohne Auffälligkeiten}';

    protected $description = 'Tageszusammenfassung versenden';

    public function handle(DailySummary $summary): int
    {
        $user = null;
        if ($name = $this->option('user')) {
            $user = User::query()->where('username', $name)->first();
            if (! $user) {
                $this->error("Benutzer „{$name}“ nicht gefunden.");

                return self::FAILURE;
            }
        }
        $this->info($summary->send($user).' Zusammenfassung(en) versendet.');

        return self::SUCCESS;
    }
}
