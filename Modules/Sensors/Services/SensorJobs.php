<?php

namespace Modules\Sensors\Services;

use App\Models\User;
use App\Support\Labels;
use Illuminate\Support\Facades\DB;
use Modules\Customers\Models\Customer;
use Modules\Network\Models\JournalEntry;
use Modules\Sensors\Contracts\SensorJobHandler;
use Modules\Sensors\Models\ScanPolicy;
use Modules\Sensors\Models\Sensor;
use Modules\Sensors\Models\SensorJob;

/** Aufträge anlegen, an Sensoren ausgeben, abschließen */
class SensorJobs
{
    /** @var array<string, class-string<SensorJobHandler>> Job-Typen anderer Module */
    private static array $handlers = [];

    public function __construct(private ScanScope $scope) {}

    /** @param  class-string<SensorJobHandler>  $handler */
    public static function register(string $type, string $handler): void
    {
        self::$handlers[$type] = $handler;
    }

    public static function handler(string $type): ?SensorJobHandler
    {
        return isset(self::$handlers[$type]) ? app(self::$handlers[$type]) : null;
    }

    /** Alle Job-Typen mit Anzeigenamen (Scans und registrierte Typen) */
    public static function types(): array
    {
        return Labels::tr(SensorJob::TYPES) + array_map(fn ($class) => app($class)->label(), self::$handlers);
    }

    /** Parameter für den Sensor bei der Abholung */
    public function paramsForSensor(SensorJob $job): array
    {
        return self::handler($job->type)?->paramsForSensor($job) ?? ($job->params ?? []);
    }

    /**
     * Scan-Auftrag für Ziele des Kunden: „discovery“ (Hosts, offene Ports) oder „vulnerability“
     * (volle Versionserkennung mit CPE, optional Nuclei auf Web-Diensten).
     *
     * @throws ScanException
     */
    public function create(string $type, Customer $customer, User $user, array $targets, ?Sensor $sensor = null, array $exclude = []): SensorJob
    {
        if (! isset(SensorJob::TYPES[$type])) {
            throw new ScanException(__('Unbekannter Scan-Typ „:type“.', ['type' => $type]));
        }
        $feature = SensorJob::REQUIRED_FEATURE[$type];
        if (! $customer->hasFeature($feature)) {
            throw new ScanException(__('Für diesen Kunden ist kein passender Vertrag hinterlegt (Merkmal „:feature“ in Cybertools).', ['feature' => $feature]));
        }
        $sensor ??= $this->pickSensor($customer);
        if (! $sensor) {
            throw new ScanException(__('Kein Sensor verfügbar: beim Kunden einen Sensor einrichten oder den lokalen Sensor des Masters aktivieren.'));
        }
        if ($sensor->isRevoked() || ! $sensor->enrolled_at || ($sensor->customer_id && $sensor->customer_id !== $customer->id)) {
            throw new ScanException(__('Sensor „:name“ ist für diesen Kunden nicht nutzbar.', ['name' => $sensor->name]));
        }
        $capabilities = $sensor->capabilities ?? [];
        if ($type !== 'discovery' && ! in_array($type, $capabilities, true)) {
            throw new ScanException(__('Sensor „:name“ kann keine Scans vom Typ „:type“ (Sensor aktualisieren).', ['name' => $sensor->name, 'type' => __(SensorJob::TYPES[$type])]));
        }

        $vuln = $type === 'vulnerability';
        $targets = $this->scope->validateTargets($customer, $sensor->site_id, $targets, $vuln ? (int) config('sensors.vulnerability.max_addresses', 1024) : null);
        $policy = $this->scope->policy($customer->id, $sensor->site_id);
        $exclusions = array_values(array_filter(array_unique(array_merge($policy['exclusions'], array_map(fn ($e) => ScanScope::normalize((string) $e), $exclude)))));

        $params = [
            'targets' => $targets, 'exclude' => $exclusions,
            'top_ports' => $vuln ? max($policy['top_ports'], (int) config('sensors.vulnerability.top_ports', 1000)) : $policy['top_ports'],
            'max_rate' => $policy['max_rate'], 'service_detection' => true,
        ];
        if ($vuln) {
            // Volle Versionserkennung liefert die CPEs für den CVE-Abgleich; Nuclei nur, wenn der Sensor es mitbringt
            $params += ['version_intensity' => 7, 'nuclei' => config('sensors.vulnerability.nuclei') && in_array('nuclei', $capabilities, true)];
        }

        $job = SensorJob::create([
            'customer_id' => $customer->id, 'site_id' => $sensor->site_id, 'sensor_id' => $sensor->id, 'type' => $type, 'status' => 'queued',
            'requested_by' => $user->id, 'params' => $params,
        ]);
        JournalEntry::record($job, $customer->id, 'ui', 'scan_requested', __(':type beauftragt: :targets über Sensor „:name“', ['type' => __(SensorJob::TYPES[$type]), 'targets' => implode(', ', $targets), 'name' => $sensor->name]));

        return $job;
    }

    /** Eigener Sensor des Kunden (online bevorzugt), sonst der lokale Sensor */
    public function pickSensor(Customer $customer): ?Sensor
    {
        $usable = fn ($q) => $q->whereNull('revoked_at')->whereNotNull('enrolled_at');
        $own = Sensor::query()->where('customer_id', $customer->id)->where($usable)->orderByDesc('last_seen_at')->first();

        return $own ?? Sensor::query()->whereNull('customer_id')->where($usable)->orderByDesc('last_seen_at')->first();
    }

    /**
     * Sensor für Aufträge anderer Module (SNMP, Automation): festgelegter Sensor, sonst eigener Sensor des Kunden mit der Fähigkeit
     * (gleicher Standort und zuletzt gesehen zuerst), sonst lokaler Sensor.
     */
    public static function pickCapable(string $customerId, ?string $siteId, string $capability, ?Sensor $fixed = null): ?Sensor
    {
        $usable = fn (?Sensor $s) => $s && ! $s->isRevoked() && $s->enrolled_at && in_array($capability, $s->capabilities ?? [], true)
            && ($s->customer_id === null || $s->customer_id === $customerId);
        if ($fixed) {
            return $usable($fixed) ? $fixed : null;
        }

        return Sensor::query()->whereNull('revoked_at')->whereNotNull('enrolled_at')
            ->where(fn ($q) => $q->where('customer_id', $customerId)->orWhereNull('customer_id'))
            ->get()->filter($usable)
            ->sortBy(fn (Sensor $s) => [$s->customer_id ? 0 : 1, $s->site_id === $siteId ? 0 : 1, -($s->last_seen_at?->getTimestamp() ?? 0)])
            ->first();
    }

    /** Nächsten Auftrag für den Sensor reservieren (atomar), Scan-Fenster beachten */
    public function claim(Sensor $sensor): ?SensorJob
    {
        $candidates = SensorJob::query()->where('sensor_id', $sensor->id)->where('status', 'queued')
            ->where(fn ($q) => $q->whereNull('not_before')->orWhere('not_before', '<=', now()))
            ->orderBy('created_at')->limit(20)->get();

        foreach ($candidates as $job) {
            // Scan-Fenster gilt nur für Scans, nicht für SNMP-Abfragen oder beauftragte Änderungen
            $window = isset(SensorJob::TYPES[$job->type]) ? $this->scope->policy($job->customer_id, $job->site_id)['window'] : null;
            if ($window instanceof ScanPolicy && ! $window->inWindow()) {
                continue;
            }
            $claimed = DB::table('sensor_jobs')->where('id', $job->id)->where('status', 'queued')
                ->update(['status' => 'running', 'claimed_at' => now(), 'updated_at' => now()]);
            if ($claimed === 1) {
                return $job->refresh();
            }
        }

        return null;
    }

    public function cancel(SensorJob $job): void
    {
        if ($job->isOpen()) {
            $job->update(['status' => 'cancelled', 'finished_at' => now()]);
            JournalEntry::record($job, $job->customer_id, 'ui', 'scan_cancelled', __('Scan abgebrochen'));
        }
    }

    /** Wartung: unabgeholte Aufträge verfallen, hängende laufende scheitern */
    public function expire(): int
    {
        $n = SensorJob::query()->where('status', 'queued')->where('created_at', '<', now()->subHours((int) config('sensors.queued_ttl_hours', 24)))
            ->update(['status' => 'expired', 'finished_at' => now(), 'error' => __('Nicht rechtzeitig vom Sensor abgeholt.')]);

        foreach (array_keys(self::types()) as $type) {
            $minutes = (int) config("sensors.{$type}.running_timeout_minutes", config('sensors.running_timeout_minutes', 120));
            $n += SensorJob::query()->where('type', $type)->where('status', 'running')->where('claimed_at', '<', now()->subMinutes($minutes))
                ->update(['status' => 'failed', 'finished_at' => now(), 'error' => __('Kein Ergebnis vom Sensor (Zeitüberschreitung).')]);
        }

        return $n;
    }
}
