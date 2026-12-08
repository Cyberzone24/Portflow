<?php

namespace Modules\Snmp\Services;

use App\Models\User;
use Modules\Network\Events\NetworkObserved;
use Modules\Network\Models\JournalEntry;
use Modules\Sensors\Contracts\SensorJobHandler;
use Modules\Sensors\Models\Sensor;
use Modules\Sensors\Models\SensorJob;
use Modules\Snmp\Models\SnmpTarget;

/**
 * SNMP-Abfragen als Sensor-Jobs: ein offener Job je Gerät (Sperre), Zugangsdaten erst bei der Abholung,
 * Auswertung der Rohdaten auf dem Master (SnmpParser → SnmpSync).
 */
class SnmpJobs implements SensorJobHandler
{
    public const TYPE = 'snmp';

    public function __construct(private SnmpParser $parser, private SnmpSync $sync) {}

    public function label(): string
    {
        return 'SNMP-Abfrage';
    }

    /** @throws SnmpException */
    public function queue(SnmpTarget $target, ?User $user = null): SensorJob
    {
        $target->loadMissing('device', 'lastJob');
        if ($target->lastJob?->isOpen()) {
            return $target->lastJob;
        }
        $host = $target->address();
        if (! $host || ! filter_var($host, FILTER_VALIDATE_IP)) {
            throw new SnmpException("Gerät „{$target->device->name}“: keine Management-IP bzw. SNMP-Adresse hinterlegt.");
        }
        $sensor = $this->pickSensor($target);
        if (! $sensor) {
            throw new SnmpException('Kein Sensor mit SNMP verfügbar: Sensor beim Kunden einrichten bzw. aktualisieren oder den lokalen Sensor des Masters aktivieren.');
        }

        $job = SensorJob::create([
            'customer_id' => $target->customer_id, 'site_id' => $sensor->site_id, 'sensor_id' => $sensor->id, 'type' => self::TYPE, 'status' => 'queued',
            'requested_by' => $user?->id,
            'params' => [
                'target_id' => $target->id, 'device_id' => $target->device_id, 'device' => $target->device->name,
                'host' => $host, 'port' => $target->port, 'version' => $target->version,
                'walks' => SnmpOids::walks($target->modules),
                'timeout' => (int) config('snmp.timeout', 3), 'retries' => (int) config('snmp.retries', 1), 'max_rows' => (int) config('snmp.max_rows', 50000),
            ],
        ]);
        $target->forceFill(['last_job_id' => $job->id])->save();

        return $job;
    }

    /** Festgelegter Sensor, sonst eigener Sensor des Kunden mit SNMP (gleicher Standort und zuletzt gesehen zuerst), sonst lokaler Sensor */
    public function pickSensor(SnmpTarget $target): ?Sensor
    {
        $usable = fn (?Sensor $s) => $s && ! $s->isRevoked() && $s->enrolled_at && in_array(self::TYPE, $s->capabilities ?? [], true)
            && ($s->customer_id === null || $s->customer_id === $target->customer_id);
        if ($target->sensor_id) {
            return $usable($target->sensor) ? $target->sensor : null;
        }
        $siteId = $target->device?->site_id;
        $candidates = Sensor::query()->whereNull('revoked_at')->whereNotNull('enrolled_at')
            ->where(fn ($q) => $q->where('customer_id', $target->customer_id)->orWhereNull('customer_id'))
            ->get()->filter($usable)
            ->sortBy(fn (Sensor $s) => [$s->customer_id ? 0 : 1, $s->site_id === $siteId ? 0 : 1, -($s->last_seen_at?->getTimestamp() ?? 0)]);

        return $candidates->first();
    }

    public function paramsForSensor(SensorJob $job): array
    {
        $target = SnmpTarget::query()->find($job->params['target_id'] ?? null);

        return ($job->params ?? []) + ($target ? ['credentials' => $target->credentials()] : []);
    }

    public function finish(SensorJob $job, string $status, array $result, ?string $error): SensorJob
    {
        $target = SnmpTarget::query()->with('device')->find($job->params['target_id'] ?? null);
        $warnings = collect(is_array($result['warnings'] ?? null) ? $result['warnings'] : [])->map(fn ($w) => is_scalar($w) ? mb_substr((string) $w, 0, 500) : null)->filter()->take(20)->values()->all();
        $errors = collect(is_array($result['errors'] ?? null) ? $result['errors'] : [])->map(fn ($e) => is_scalar($e) ? mb_substr((string) $e, 0, 300) : null)->filter()->take(40)->all();
        $summary = array_filter([
            'scanner' => is_string($result['scanner'] ?? null) ? mb_substr($result['scanner'], 0, 80) : null,
            'duration_ms' => is_numeric($result['duration_ms'] ?? null) ? (int) $result['duration_ms'] : null,
            'errors' => $errors ?: null,
        ]);

        if ($status === 'done' && ! $target) {
            [$status, $error] = ['failed', 'SNMP-Zugang wurde inzwischen gelöscht.'];
        }
        if ($status === 'done') {
            $snapshot = $this->parser->parse(is_array($result['walks'] ?? null) ? $result['walks'] : []);
            if (! $snapshot['interfaces']) {
                [$status, $error] = ['failed', 'Keine Interfaces gelesen (IF-MIB nicht freigegeben?)'.($errors ? ': '.implode('; ', array_slice($errors, 0, 3)) : '')];
            } else {
                foreach ($errors as $walk => $message) {
                    $warnings[] = "{$walk}: {$message}";
                }
                $summary += $this->sync->apply($target, $snapshot, $warnings);
                $warnings = $target->snapshot['warnings'] ?? $warnings;
            }
        }
        $summary['warnings'] = $warnings ?: null;
        $job->update(['status' => $status, 'result' => array_filter($summary, fn ($v) => $v !== null), 'error' => $error ? mb_substr($error, 0, 5000) : null, 'finished_at' => now()]);

        if ($target) {
            $wasFailed = $target->last_status === 'failed';
            $target->forceFill([
                'last_poll_at' => now(),
                'last_status' => $status === 'done' ? ($warnings ? 'partial' : 'ok') : 'failed',
                'last_error' => $status === 'done' ? ($warnings ? implode("\n", array_slice($warnings, 0, 10)) : null) : mb_substr((string) $error, 0, 2000),
                'last_stats' => $status === 'done' ? $summary : $target->last_stats,
            ])->save();
            // Journal nur beim Wechsel, nicht bei jeder Abfrage
            if ($status !== 'done' && ! $wasFailed) {
                JournalEntry::record($target->device, $target->customer_id, 'snmp', 'snmp_failed', "SNMP-Abfrage {$target->device->name} fehlgeschlagen: ".mb_substr((string) $error, 0, 200));
            } elseif ($status === 'done' && $wasFailed) {
                JournalEntry::record($target->device, $target->customer_id, 'snmp', 'snmp_recovered', "SNMP-Abfrage {$target->device->name} wieder erfolgreich");
            }
        }
        if ($status === 'done') {
            NetworkObserved::dispatch($job->customer_id, 'snmp');
        }

        return $job;
    }
}
