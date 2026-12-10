<?php

namespace App\Console\Commands;

use App\Models\CustomerStat;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Carbon;
use Modules\Automation\Models\AutomationChange;
use Modules\Network\Models\JournalEntry;
use Modules\Security\Models\CheckRun;
use Modules\Sensors\Models\ScanHost;
use Modules\Sensors\Models\SensorJob;
use Modules\Sensors\Models\VulnObservation;
use Spatie\Activitylog\Models\Activity;

/**
 * Verlauf und Protokolle nach den Fristen aus portflow.retention löschen (#24).
 * Dokumentation selbst (Geräte, Ports, Verbindungen, Befunde) wird nie angefasst.
 */
class CleanupCommand extends Command
{
    protected $signature = 'portflow:cleanup {--dry-run : Nur zählen, nichts löschen}';

    protected $description = 'Löscht alte Journal-, Protokoll-, Job- und Scan-Einträge nach den Aufbewahrungsfristen';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        $rows = [];
        foreach ($this->areas() as [$label, $key, $query]) {
            $days = (int) config("portflow.retention.{$key}", 0);
            if ($days <= 0) {
                $rows[] = [$label, 'unbegrenzt', '–'];

                continue;
            }
            $builder = $query(now()->subDays($days));
            $count = $dry ? $builder->count() : $builder->delete();
            $rows[] = [$label, "{$days} Tage", $count];
        }

        $this->table(['Bereich', 'Frist', $dry ? 'würde löschen' : 'gelöscht'], $rows);

        return self::SUCCESS;
    }

    /** @return list<array{string, string, callable(Carbon): Builder}> Bezeichnung, Frist aus portflow.retention, Abfrage */
    private function areas(): array
    {
        return [
            ['Journal', 'journal', fn (Carbon $before) => JournalEntry::query()->where('created_at', '<', $before)],
            ['Aktivitätsprotokoll', 'activity', fn (Carbon $before) => Activity::query()->where('created_at', '<', $before)],
            ['Gelesene Benachrichtigungen', 'notifications', fn (Carbon $before) => DatabaseNotification::query()
                ->whereNotNull('read_at')->where('created_at', '<', $before)],
            ['Sensor-Jobs (abgeschlossen)', 'sensor_jobs', fn (Carbon $before) => SensorJob::query()
                ->whereIn('status', ['done', 'failed', 'cancelled', 'expired'])
                ->whereRaw('COALESCE(finished_at, updated_at) < ?', [$before])],
            ['Automation-Änderungen (abgeschlossen)', 'automation', fn (Carbon $before) => AutomationChange::query()
                ->whereNotIn('status', AutomationChange::OPEN)->where('updated_at', '<', $before)],
            ['Prüfläufe', 'check_runs', fn (Carbon $before) => CheckRun::query()->where('started_at', '<', $before)],
            ['Scan-Hosts (nicht mehr gesehen)', 'scan_results', fn (Carbon $before) => ScanHost::query()->where('last_seen_at', '<', $before)],
            ['Schwachstellen (nicht mehr gesehen)', 'scan_results', fn (Carbon $before) => VulnObservation::query()->where('observed_at', '<', $before)],
            ['Statistik-Tageswerte', 'stats', fn (Carbon $before) => CustomerStat::query()->where('day', '<', $before->toDateString())],
        ];
    }
}
