<?php

namespace Modules\Sensors\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Modules\Customers\Models\Customer;
use Modules\Network\Models\JournalEntry;
use Modules\Sensors\Models\ScanPolicy;
use Modules\Sensors\Models\Sensor;
use Modules\Sensors\Models\SensorJob;

/** Aufträge anlegen, an Sensoren ausgeben, abschließen */
class SensorJobs
{
    public function __construct(private ScanScope $scope) {}

    /**
     * Discovery-Auftrag (Ping- und Port-Scan) für Ziele des Kunden.
     *
     * @throws ScanException
     */
    public function createDiscovery(Customer $customer, User $user, array $targets, ?Sensor $sensor = null, array $exclude = []): SensorJob
    {
        $feature = SensorJob::REQUIRED_FEATURE['discovery'];
        if (! $customer->hasFeature($feature)) {
            throw new ScanException('Für diesen Kunden ist kein Vertrag mit Netzwerk-Scan hinterlegt (Merkmal „'.$feature.'“ in Cybertools).');
        }
        $sensor ??= $this->pickSensor($customer);
        if (! $sensor) {
            throw new ScanException('Kein Sensor verfügbar: beim Kunden einen Sensor einrichten oder den lokalen Sensor des Masters aktivieren.');
        }
        if ($sensor->isRevoked() || ! $sensor->enrolled_at || ($sensor->customer_id && $sensor->customer_id !== $customer->id)) {
            throw new ScanException("Sensor „{$sensor->name}“ ist für diesen Kunden nicht nutzbar.");
        }

        $targets = $this->scope->validateTargets($customer, $sensor->site_id, $targets);
        $policy = $this->scope->policy($customer->id, $sensor->site_id);
        $exclusions = array_values(array_filter(array_unique(array_merge($policy['exclusions'], array_map(fn ($e) => ScanScope::normalize((string) $e), $exclude)))));

        $job = SensorJob::create([
            'customer_id' => $customer->id, 'site_id' => $sensor->site_id, 'sensor_id' => $sensor->id, 'type' => 'discovery', 'status' => 'queued',
            'requested_by' => $user->id,
            'params' => ['targets' => $targets, 'exclude' => $exclusions, 'top_ports' => $policy['top_ports'], 'max_rate' => $policy['max_rate'], 'service_detection' => true],
        ]);
        JournalEntry::record($job, $customer->id, 'ui', 'scan_requested', 'Discovery beauftragt: '.implode(', ', $targets)." über Sensor „{$sensor->name}“");

        return $job;
    }

    /** Eigener Sensor des Kunden (online bevorzugt), sonst der lokale Sensor */
    public function pickSensor(Customer $customer): ?Sensor
    {
        $usable = fn ($q) => $q->whereNull('revoked_at')->whereNotNull('enrolled_at');
        $own = Sensor::query()->where('customer_id', $customer->id)->where($usable)->orderByDesc('last_seen_at')->first();

        return $own ?? Sensor::query()->whereNull('customer_id')->where($usable)->orderByDesc('last_seen_at')->first();
    }

    /** Nächsten Auftrag für den Sensor reservieren (atomar), Scan-Fenster beachten */
    public function claim(Sensor $sensor): ?SensorJob
    {
        $candidates = SensorJob::query()->where('sensor_id', $sensor->id)->where('status', 'queued')
            ->where(fn ($q) => $q->whereNull('not_before')->orWhere('not_before', '<=', now()))
            ->orderBy('created_at')->limit(20)->get();

        foreach ($candidates as $job) {
            $window = $this->scope->policy($job->customer_id, $job->site_id)['window'];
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
            JournalEntry::record($job, $job->customer_id, 'ui', 'scan_cancelled', 'Scan abgebrochen');
        }
    }

    /** Wartung: unabgeholte Aufträge verfallen, hängende laufende scheitern */
    public function expire(): int
    {
        $n = SensorJob::query()->where('status', 'queued')->where('created_at', '<', now()->subHours((int) config('sensors.queued_ttl_hours', 24)))
            ->update(['status' => 'expired', 'finished_at' => now(), 'error' => 'Nicht rechtzeitig vom Sensor abgeholt.']);

        return $n + SensorJob::query()->where('status', 'running')->where('claimed_at', '<', now()->subMinutes((int) config('sensors.running_timeout_minutes', 120)))
            ->update(['status' => 'failed', 'finished_at' => now(), 'error' => 'Kein Ergebnis vom Sensor (Zeitüberschreitung).']);
    }
}
