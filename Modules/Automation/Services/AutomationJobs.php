<?php

namespace Modules\Automation\Services;

use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Automation\Models\AutomationBatch;
use Modules\Automation\Models\AutomationChange;
use Modules\Automation\Models\AutomationTarget;
use Modules\Network\Models\Device;
use Modules\Network\Models\JournalEntry;
use Modules\Sensors\Contracts\SensorJobHandler;
use Modules\Sensors\Models\SensorJob;
use Modules\Sensors\Services\SensorJobs;
use Modules\Snmp\Models\SnmpTarget;
use Modules\Snmp\Services\SnmpJobs;
use Throwable;

/**
 * Änderungen als Sensor-Job: alle ausgewählten Änderungen eines Geräts in einer SSH-Sitzung, ein offener Job je Gerät (Sperre).
 * Zugangsdaten und Host-Key kommen erst bei der Abholung dazu. Danach SNMP-Abfrage, damit das Ist sofort stimmt.
 */
class AutomationJobs implements SensorJobHandler
{
    public const TYPE = 'automation';

    /** Sensor-Fähigkeit für @pause/@commit in Befehlslisten */
    public const DIRECTIVES = 'automation_directives';

    /** Status, die der Sensor je Änderung melden darf */
    private const RESULT_STATUSES = ['done', 'failed', 'skipped', 'discarded', 'rolled_back', 'rollback_failed'];

    public function __construct(private AutomationTemplates $templates) {}

    public function label(): string
    {
        return __('Konfigurationsänderung');
    }

    /** Zugang des Geräts; bei Stack-Mitgliedern der Zugang eines anderen Geräts im Stack (Stack-Master) */
    public static function targetFor(Device $device): ?AutomationTarget
    {
        $own = AutomationTarget::query()->where('device_id', $device->id)->first();
        if ($own || ! $device->stack_group) {
            return $own;
        }

        return AutomationTarget::query()->where('customer_id', $device->customer_id)
            ->whereHas('device', fn ($q) => $q->where('stack_group', $device->stack_group))->first();
    }

    /**
     * @param  Collection<int, AutomationChange>  $changes
     *
     * @throws AutomationException
     */
    public function queue(AutomationTarget $target, Collection $changes, ?User $user = null, ?string $strategy = null): SensorJob
    {
        $target->loadMissing('device', 'sensor');
        $this->reconcile($target);
        $changes = $changes->filter(fn (AutomationChange $c) => $c->status === 'pending' && $c->device_id === $target->device_id)->values();
        if ($changes->isEmpty()) {
            throw new AutomationException(__('Keine vorgemerkten Änderungen für dieses Gerät.'));
        }
        if ($changes->pluck('profile')->unique()->count() > 1 || $changes->first()->profile !== $target->profile) {
            throw new AutomationException(__('Änderungen wurden für ein anderes Geräteprofil erstellt: entfernen und neu anlegen.'));
        }
        $host = $target->address();
        if (! $host || ! filter_var($host, FILTER_VALIDATE_IP)) {
            throw new AutomationException(__('Gerät „:name“: keine Management-IP bzw. SSH-Adresse hinterlegt.', ['name' => $target->device->name]));
        }
        // Pausen und Zwischen-Commits (z. B. PoE-Neustart) versteht erst ein aktueller Sensor
        $directives = $changes->contains(fn (AutomationChange $c) => AutomationTemplates::usesDirectives($c->commands ?? []));
        $sensor = SensorJobs::pickCapable($target->customer_id, $target->device->site_id, $directives ? self::DIRECTIVES : self::TYPE, $target->sensor);
        if (! $sensor) {
            throw new AutomationException($directives
                ? __('Kein Sensor verfügbar, der Pausen und Zwischen-Commits ausführen kann: Sensor aktualisieren.')
                : __('Kein Sensor mit SSH-Automation verfügbar: Sensor beim Kunden einrichten bzw. aktualisieren oder den lokalen Sensor des Masters aktivieren.'));
        }

        return DB::transaction(function () use ($target, $changes, $user, $strategy, $host, $sensor) {
            // Sperre je Gerät: nur ein offener Job
            $locked = AutomationTarget::query()->whereKey($target->id)->lockForUpdate()->first();
            if ($locked->last_job_id && SensorJob::query()->whereKey($locked->last_job_id)->whereIn('status', ['queued', 'running'])->exists()) {
                throw new AutomationException(__('Für dieses Gerät läuft bereits eine Ausführung.'), AutomationException::LOCKED);
            }
            $job = SensorJob::create([
                'customer_id' => $target->customer_id, 'site_id' => $sensor->site_id, 'sensor_id' => $sensor->id, 'type' => self::TYPE, 'status' => 'queued',
                'requested_by' => $user?->id,
                'params' => [
                    'target_id' => $target->id, 'device_id' => $target->device_id, 'device' => $target->device->name,
                    'host' => $host, 'port' => $target->port, 'username' => $target->username,
                    'timeout' => (int) config('automation.timeout', 20),
                    'profile' => $this->templates->sessionProfile($target->profile),
                    'strategy' => $strategy ?: $target->strategy(), 'save' => $target->save,
                    'changes' => $changes->map(fn (AutomationChange $c) => ['id' => $c->id, 'commands' => $c->commands, 'rollback' => $c->rollback ?? []])->all(),
                ],
            ]);
            AutomationChange::query()->whereIn('id', $changes->pluck('id'))->where('status', 'pending')
                ->update(['status' => 'queued', 'sensor_job_id' => $job->id, 'executed_by' => $user?->id, 'error' => null, 'updated_at' => now()]);
            $target->forceFill(['last_job_id' => $job->id])->save();
            JournalEntry::record($target->device, $target->customer_id, 'automation', 'automation_queued',
                __(':count Änderung(en) für :name an Sensor „:sensor“ übergeben', ['count' => $changes->count(), 'name' => $target->device->name, 'sensor' => $sensor->name]));

            return $job;
        });
    }

    public function paramsForSensor(SensorJob $job): array
    {
        $target = AutomationTarget::query()->find($job->params['target_id'] ?? null);

        return ($job->params ?? []) + ($target ? ['credentials' => $target->credentials(), 'host_key' => $target->host_key] : []);
    }

    public function finish(SensorJob $job, string $status, array $result, ?string $error): SensorJob
    {
        $target = AutomationTarget::query()->with('device')->find($job->params['target_id'] ?? null);
        $changes = AutomationChange::query()->where('sensor_job_id', $job->id)->where('status', 'queued')->with('port')->get()->keyBy('id');
        $reported = collect(is_array($result['changes'] ?? null) ? $result['changes'] : [])->filter(fn ($c) => is_array($c) && is_string($c['id'] ?? null))->keyBy('id');
        $warnings = collect(is_array($result['warnings'] ?? null) ? $result['warnings'] : [])->filter(fn ($w) => is_scalar($w))->map(fn ($w) => mb_substr((string) $w, 0, 500))->take(20)->values()->all();
        $aborted = is_string($result['aborted'] ?? null) ? mb_substr($result['aborted'], 0, 1000) : null;

        if ($status !== 'done') {
            // Sensor hat vor bzw. ohne Ausführung abgebrochen (Verbindung, Anmeldung, Host-Key): Änderungen bleiben vorgemerkt
            foreach ($changes as $change) {
                $change->update(['status' => 'pending', 'error' => mb_substr((string) $error, 0, 2000)]);
            }
        } else {
            foreach ($changes as $id => $change) {
                $r = $reported->get($id);
                $changeStatus = in_array($r['status'] ?? null, self::RESULT_STATUSES, true) ? $r['status'] : 'failed';
                $change->update([
                    'status' => $changeStatus,
                    'result' => ['commands' => $this->commandResults($r['commands'] ?? []), 'rollback' => $this->commandResults($r['rollback'] ?? [])],
                    'error' => $r ? ($changeStatus === 'failed' ? $this->firstError($r['commands'] ?? []) ?? $aborted : null) : __('Kein Ergebnis vom Sensor für diese Änderung.'),
                    'executed_at' => now(),
                ]);
                $this->journal($change, $target);
            }
        }

        $hostKey = is_string($result['host_key'] ?? null) && preg_match('#^SHA256:[A-Za-z0-9+/]{43}$#', $result['host_key']) ? $result['host_key'] : null;
        $counts = $changes->countBy(fn ($c) => $c->status)->all();
        $summary = array_filter([
            'ok' => $status === 'done' ? (bool) ($result['ok'] ?? false) : null,
            'committed' => is_bool($result['committed'] ?? null) ? $result['committed'] : null,
            'saved' => is_bool($result['saved'] ?? null) ? $result['saved'] : null,
            'aborted' => $aborted, 'warnings' => $warnings ?: null, 'changes' => $counts ?: null, 'host_key' => $hostKey,
            'scanner' => is_string($result['scanner'] ?? null) ? mb_substr($result['scanner'], 0, 80) : null,
            'transcript' => is_string($result['transcript'] ?? null) ? mb_substr($result['transcript'], -50000) : null,
        ], fn ($v) => $v !== null);
        $job->update(['status' => $status, 'result' => $summary, 'error' => $error ? mb_substr($error, 0, 5000) : null, 'finished_at' => now()]);

        if ($target) {
            if ($hostKey && ! $target->host_key) {
                $target->host_key = $hostKey; // Trust on first use; Abweichungen lehnt der Sensor danach ab
                JournalEntry::record($target->device, $target->customer_id, 'automation', 'automation_host_key', __('SSH-Host-Key von :name gespeichert: :host_key', ['name' => $target->device->name, 'host_key' => $hostKey]));
            }
            $done = ($counts['done'] ?? 0) > 0;
            $target->forceFill([
                'last_run_at' => now(),
                'last_status' => $status !== 'done' ? 'failed' : (($result['ok'] ?? false) && ! $aborted ? 'ok' : ($done ? 'partial' : 'failed')),
                'last_error' => $status !== 'done' ? mb_substr((string) $error, 0, 2000) : ($aborted ?? ($warnings ? implode("\n", $warnings) : null)),
            ])->save();
            if ($status !== 'done') {
                JournalEntry::record($target->device, $target->customer_id, 'automation', 'automation_failed', __('Ausführung auf :name fehlgeschlagen: :error', ['name' => $target->device->name, 'error' => mb_substr((string) $error, 0, 200)]));
            }
            if ($status === 'done' && ($done || ($counts['rolled_back'] ?? 0) > 0)) {
                $this->refreshObserved($target);
            }
        }

        // Rollout über mehrere Geräte: nächstes Gerät anstoßen bzw. anhalten (#21)
        foreach ($changes->pluck('batch_id')->filter()->unique() as $batchId) {
            if ($batch = AutomationBatch::query()->find($batchId)) {
                app(AutomationBatches::class)->jobFinished($batch, $changes->where('batch_id', $batchId)->values());
            }
        }

        return $job;
    }

    /** Änderungen, deren Job ohne Ergebnis endete (verfallen, abgebrochen, Zeitüberschreitung), wieder auflösen */
    public function reconcile(AutomationTarget $target): void
    {
        $stuck = AutomationChange::query()->where('device_id', $target->device_id)->where('status', 'queued')
            ->whereHas('job', fn ($q) => $q->whereNotIn('status', ['queued', 'running', 'done']))->with('job')->get();
        foreach ($stuck as $change) {
            $neverRan = in_array($change->job->status, ['expired', 'cancelled'], true) || ! $change->job->claimed_at;
            $change->update($neverRan
                ? ['status' => 'pending', 'error' => $change->job->error ?: __('Auftrag wurde nicht ausgeführt.')]
                : ['status' => 'failed', 'error' => __(':error Zustand am Gerät prüfen.', ['error' => $change->job->error ?: __('Kein Ergebnis vom Sensor.')]), 'executed_at' => now()]);
        }
        // Gelöschte Jobs (Aufräumen) wie nie ausgeführt behandeln
        AutomationChange::query()->where('device_id', $target->device_id)->where('status', 'queued')->whereNull('sensor_job_id')
            ->update(['status' => 'pending', 'updated_at' => now()]);
    }

    private function journal(AutomationChange $change, ?AutomationTarget $target): void
    {
        $label = config("automation.templates.{$change->template}.label", $change->template);
        $where = ($target?->device->name ?? __('Gerät')).($change->port ? " / {$change->port->name}" : '');
        $text = __(AutomationChange::STATUSES[$change->status] ?? $change->status);
        JournalEntry::record($change->port ?? $change->device, $change->customer_id, 'automation', "automation_{$change->status}",
            __(':label auf :where: :status', ['label' => $label, 'where' => $where, 'status' => $text]).($change->error ? ' – '.mb_substr($change->error, 0, 200) : ''), ['change_id' => $change->id]);
    }

    /** Nach einer Änderung Ist-Daten neu abfragen (falls das Gerät per SNMP eingebunden ist) */
    private function refreshObserved(AutomationTarget $target): void
    {
        if (! class_exists(SnmpTarget::class)) {
            return;
        }
        $snmp = SnmpTarget::query()->where('device_id', $target->device_id)->where('enabled', true)->first();
        if ($snmp) {
            try {
                app(SnmpJobs::class)->queue($snmp);
            } catch (Throwable) {
                // SNMP-Abfrage ist nur eine Beschleunigung; der reguläre Zeitplan holt es nach
            }
        }
    }

    private function commandResults(mixed $commands): array
    {
        return collect(is_array($commands) ? $commands : [])->filter(fn ($c) => is_array($c) && is_string($c['command'] ?? null))->take(200)
            ->map(fn ($c) => [
                'command' => mb_substr($c['command'], 0, 500),
                'status' => in_array($c['status'] ?? null, ['ok', 'error', 'skipped'], true) ? $c['status'] : 'error',
                'output' => is_string($c['output'] ?? null) && $c['output'] !== '' ? mb_substr($c['output'], -2000) : null,
            ])->values()->all();
    }

    private function firstError(mixed $commands): ?string
    {
        foreach ($this->commandResults($commands) as $c) {
            if ($c['status'] === 'error') {
                return mb_substr("{$c['command']}: ".trim((string) $c['output']), 0, 2000);
            }
        }

        return null;
    }
}
