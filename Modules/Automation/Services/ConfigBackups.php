<?php

namespace Modules\Automation\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Modules\Automation\Models\AutomationTarget;
use Modules\Automation\Models\DeviceConfig;
use Modules\Network\Models\JournalEntry;
use Modules\Notifications\Services\Notifier;
use Modules\Notifications\Support\Alert;
use Modules\Sensors\Contracts\SensorJobHandler;
use Modules\Sensors\Models\SensorJob;
use Modules\Sensors\Services\SensorJobs;
use SebastianBergmann\Diff\Differ;
use SebastianBergmann\Diff\Output\UnifiedDiffOutputBuilder;
use Throwable;

/**
 * Konfigurationssicherung per SSH über den Sensor (#53).
 * Der Sensor liefert die laufende Konfiguration; gespeichert wird nur bei Änderung (Hash ohne wechselnde Zeilen),
 * verschlüsselt in device_configs. Im Sensor-Job selbst steht nie die Konfiguration, nur eine Zusammenfassung.
 */
class ConfigBackups implements SensorJobHandler
{
    public const TYPE = 'config_backup';

    private const DIFF_ADDED = 1;

    private const DIFF_REMOVED = 2;

    public function __construct(private AutomationTemplates $templates) {}

    public function label(): string
    {
        return 'Konfigurationssicherung';
    }

    /** Befehl und Filter der Gerätefamilie des Profils */
    public function family(AutomationTarget $target): ?array
    {
        $family = $this->templates->profiles()[$target->profile]['family'] ?? null;

        return $family ? config("automation.backup.families.{$family}") : null;
    }

    /** @throws AutomationException */
    public function queue(AutomationTarget $target, ?User $user = null): SensorJob
    {
        $target->loadMissing('device', 'sensor');
        $family = $this->family($target);
        if (! $family) {
            throw new AutomationException(__('Für das Profil „:profile“ ist keine Sicherung hinterlegt.', ['profile' => $target->profile]));
        }
        $host = $target->address();
        if (! $host || ! filter_var($host, FILTER_VALIDATE_IP)) {
            throw new AutomationException(__('Gerät „:name“: keine Management-IP bzw. SSH-Adresse hinterlegt.', ['name' => $target->device->name]));
        }
        $sensor = SensorJobs::pickCapable($target->customer_id, $target->device->site_id, self::TYPE, $target->sensor);
        if (! $sensor) {
            throw new AutomationException(__('Kein Sensor mit Konfigurationssicherung verfügbar: Sensor beim Kunden einrichten bzw. aktualisieren.'));
        }

        return DB::transaction(function () use ($target, $user, $host, $sensor, $family) {
            $locked = AutomationTarget::query()->whereKey($target->id)->lockForUpdate()->first();
            if ($locked->backup_job_id && SensorJob::query()->whereKey($locked->backup_job_id)->whereIn('status', ['queued', 'running'])->exists()) {
                throw new AutomationException(__('Für dieses Gerät läuft bereits eine Sicherung.'));
            }
            $profile = $this->templates->sessionProfile($target->profile);
            $job = SensorJob::create([
                'customer_id' => $target->customer_id, 'site_id' => $sensor->site_id, 'sensor_id' => $sensor->id, 'type' => self::TYPE, 'status' => 'queued',
                'requested_by' => $user?->id,
                'params' => [
                    'target_id' => $target->id, 'device_id' => $target->device_id, 'device' => $target->device->name,
                    'host' => $host, 'port' => $target->port, 'username' => $target->username,
                    'timeout' => (int) config('automation.timeout', 20),
                    'command' => $family['command'], 'command_timeout' => (int) config('automation.backup.timeout', 120),
                    'max_bytes' => (int) config('automation.backup.max_bytes', 5 * 1024 * 1024),
                    // Nur lesen: kein Konfigurationsmodus, kein Commit, kein Speichern
                    'profile' => ['prompt' => $profile['prompt'], 'pre' => $profile['pre'], 'confirm' => $profile['confirm'], 'errors' => $profile['errors']],
                ],
            ]);
            $target->forceFill(['backup_job_id' => $job->id])->save();

            return $job;
        });
    }

    /** Nächtliche Sicherung aller Zugänge mit „backup“; Fehler beim Beauftragen landen am Zugang */
    public function queueDue(): array
    {
        $stats = ['queued' => 0, 'failed' => 0];
        AutomationTarget::query()->where('backup', true)->whereHas('customer', fn ($q) => $q->whereNull('archived_at'))->with('device', 'sensor')
            ->each(function (AutomationTarget $target) use (&$stats) {
                try {
                    $this->queue($target);
                    $stats['queued']++;
                } catch (AutomationException $e) {
                    $target->forceFill(['backup_at' => now(), 'backup_status' => 'failed', 'backup_error' => $e->getMessage()])->save();
                    $stats['failed']++;
                }
            });

        return $stats;
    }

    public function paramsForSensor(SensorJob $job): array
    {
        $target = AutomationTarget::query()->find($job->params['target_id'] ?? null);

        return ($job->params ?? []) + ($target ? ['credentials' => $target->credentials(), 'host_key' => $target->host_key] : []);
    }

    public function finish(SensorJob $job, string $status, array $result, ?string $error): SensorJob
    {
        $target = AutomationTarget::query()->with('device', 'customer')->find($job->params['target_id'] ?? null);
        $raw = is_string($result['config'] ?? null) ? $result['config'] : '';
        $hostKey = is_string($result['host_key'] ?? null) && preg_match('#^SHA256:[A-Za-z0-9+/]{43}$#', $result['host_key']) ? $result['host_key'] : null;
        $family = $target ? $this->family($target) : null;
        $content = $this->normalize($raw, $family['ignore'] ?? []);

        if ($status === 'done' && trim($content) === '') {
            [$status, $error] = ['failed', $error ?: __('Der Sensor hat keine Konfiguration geliefert.')];
        }
        if ($status === 'done' && strlen($content) > (int) config('automation.backup.max_bytes', 5 * 1024 * 1024)) {
            [$status, $error] = ['failed', __('Konfiguration ist größer als erlaubt (automation.backup.max_bytes).')];
        }

        $summary = ['host_key' => $hostKey, 'scanner' => is_string($result['scanner'] ?? null) ? mb_substr($result['scanner'], 0, 80) : null];
        if ($status === 'done' && $target) {
            $version = $this->store($target, $job, $content);
            $summary += ['changed' => $version->wasRecentlyCreated, 'version_id' => $version->id, 'lines' => $version->lines];
        }
        $job->update(['status' => $status, 'result' => array_filter($summary, fn ($v) => $v !== null), 'error' => $error ? mb_substr($error, 0, 5000) : null, 'finished_at' => now()]);

        if ($target) {
            if ($hostKey && ! $target->host_key) {
                $target->host_key = $hostKey; // Trust on first use, wie bei Änderungen
                JournalEntry::record($target->device, $target->customer_id, 'automation', 'automation_host_key', __('SSH-Host-Key von :name gespeichert: :host_key', ['name' => $target->device->name, 'host_key' => $hostKey]));
            }
            $wasOk = $target->backup_status !== 'failed';
            $target->forceFill(['backup_at' => now(), 'backup_status' => $status === 'done' ? 'ok' : 'failed',
                'backup_error' => $status === 'done' ? null : mb_substr((string) $error, 0, 2000)])->save();
            if ($status !== 'done' && $wasOk) {
                $this->notify(new Alert('config_backup_failed', 'minimal', __('Konfigurationssicherung von :name fehlgeschlagen', ['name' => $target->device->name]),
                    [mb_substr((string) $error, 0, 300)], $target->customer_id, $target->customer?->name, "/devices/{$target->device_id}", "config-backup:{$target->id}:failed"));
            }
        }

        return $job;
    }

    /** Neue Version bei geändertem Inhalt, sonst den letzten Stand bestätigen */
    private function store(AutomationTarget $target, SensorJob $job, string $content): DeviceConfig
    {
        $hash = hash('sha256', $content);
        $latest = DeviceConfig::query()->where('device_id', $target->device_id)->newest()->first();
        if ($latest && $latest->hash === $hash) {
            $latest->update(['last_seen_at' => now()]);

            return $latest;
        }
        [$added, $removed] = $latest ? $this->counts($latest->content, $content) : [null, null];
        $version = DeviceConfig::create([
            'customer_id' => $target->customer_id, 'device_id' => $target->device_id, 'sensor_job_id' => $job->id, 'content' => $content, 'hash' => $hash,
            'size' => strlen($content), 'lines' => substr_count($content, "\n") + 1, 'added' => $added, 'removed' => $removed,
            'fetched_at' => now(), 'last_seen_at' => now(),
        ]);
        $name = $target->device->name;
        if ($latest) {
            JournalEntry::record($target->device, $target->customer_id, 'automation', 'config_changed',
                __('Konfiguration von :name geändert (+:added/−:removed Zeilen)', ['name' => $name, 'added' => $added, 'removed' => $removed]), ['config_id' => $version->id, 'previous_id' => $latest->id]);
            // Änderungen über Portflow selbst sind erwartet; alles andere meldet sich
            $viaPortflow = SensorJob::query()->where('type', AutomationJobs::TYPE)->where('params->target_id', $target->id)
                ->where('finished_at', '>', $latest->last_seen_at)->exists();
            $this->notify(new Alert('config_changed', $viaPortflow ? 'all' : 'progress', __('Konfiguration von :name geändert', ['name' => $name]),
                ["+{$added} / −{$removed} Zeilen".($viaPortflow ? __(' (nach Änderung über Portflow)') : '')],
                $target->customer_id, $target->customer?->name, "/devices/{$target->device_id}?config={$version->id}", "config:{$version->id}"));
        } else {
            JournalEntry::record($target->device, $target->customer_id, 'automation', 'config_saved', __('Konfiguration von :name erstmals gesichert (:lines Zeilen)', ['name' => $name, 'lines' => $version->lines]),
                ['config_id' => $version->id]);
        }

        return $version;
    }

    /** Zeilenenden vereinheitlichen, Steuerzeichen und wechselnde Zeilen entfernen */
    public function normalize(string $raw, array $ignore = []): string
    {
        $text = preg_replace('/\x1b\[[0-9;?]*[A-Za-z]/', '', str_replace(["\r\n", "\r"], "\n", $raw)) ?? '';
        $text = preg_replace('/[^\P{C}\n\t]/u', '', $text) ?? '';
        $lines = array_map('rtrim', explode("\n", $text));
        $patterns = array_map(fn ($p) => '#'.str_replace('#', '\#', $p).'#', $ignore);
        $lines = array_values(array_filter($lines, function ($line) use ($patterns) {
            foreach ($patterns as $p) {
                if (@preg_match($p, $line) === 1) {
                    return false;
                }
            }

            return true;
        }));

        return trim(implode("\n", $lines), "\n");
    }

    /** @return array{int, int} hinzugefügte und entfernte Zeilen */
    public function counts(string $old, string $new): array
    {
        $added = $removed = 0;
        foreach ((new Differ(new UnifiedDiffOutputBuilder))->diffToArray($old, $new) as [, $type]) {
            $added += (int) ($type === self::DIFF_ADDED);
            $removed += (int) ($type === self::DIFF_REMOVED);
        }

        return [$added, $removed];
    }

    /**
     * Zeilen-Diff in Abschnitten mit Kontext, für die Anzeige.
     *
     * @return array{added: int, removed: int, hunks: list<list<array{type: string, old: ?int, new: ?int, text: string}>>}
     */
    public function diff(string $old, string $new, int $context = 3): array
    {
        $rows = [];
        $o = $n = 0;
        foreach ((new Differ(new UnifiedDiffOutputBuilder))->diffToArray($old, $new) as [$line, $type]) {
            if ($type !== 0 && $type !== self::DIFF_ADDED && $type !== self::DIFF_REMOVED) {
                continue; // Hinweise wie „kein Zeilenumbruch am Ende“
            }
            $text = rtrim((string) $line, "\n");
            $rows[] = match ($type) {
                self::DIFF_ADDED => ['type' => '+', 'old' => null, 'new' => ++$n, 'text' => $text],
                self::DIFF_REMOVED => ['type' => '-', 'old' => ++$o, 'new' => null, 'text' => $text],
                default => ['type' => ' ', 'old' => ++$o, 'new' => ++$n, 'text' => $text],
            };
        }

        // Nur geänderte Zeilen mit Kontext zeigen
        $show = [];
        foreach ($rows as $i => $row) {
            if ($row['type'] !== ' ') {
                for ($j = max(0, $i - $context); $j <= min(count($rows) - 1, $i + $context); $j++) {
                    $show[$j] = true;
                }
            }
        }
        $hunks = [];
        $current = [];
        $last = null;
        foreach (array_keys($show) as $i) {
            if ($last !== null && $i !== $last + 1 && $current) {
                $hunks[] = $current;
                $current = [];
            }
            $current[] = $rows[$i];
            $last = $i;
        }
        if ($current) {
            $hunks[] = $current;
        }
        $types = array_count_values(array_column($rows, 'type'));

        return ['added' => $types['+'] ?? 0, 'removed' => $types['-'] ?? 0, 'hunks' => $hunks];
    }

    /** Unified Diff als Text (Download, API) */
    public function unified(string $old, string $new, string $fromLabel, string $toLabel): string
    {
        $builder = new UnifiedDiffOutputBuilder("--- {$fromLabel}\n+++ {$toLabel}\n", true);

        return (new Differ($builder))->diff($old, $new);
    }

    private function notify(Alert $alert): void
    {
        if (! class_exists(Notifier::class)) {
            return;
        }
        try {
            app(Notifier::class)->send($alert);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
