<?php

namespace Modules\Sensors\Services;

use App\Support\Mac;
use Illuminate\Support\Facades\DB;
use Modules\Network\Events\NetworkObserved;
use Modules\Network\Models\Device;
use Modules\Network\Models\DevicePort;
use Modules\Network\Models\JournalEntry;
use Modules\Sensors\Models\ScanHost;
use Modules\Sensors\Models\SensorJob;

/**
 * Ergebnis eines Discovery-Jobs übernehmen. Nur Hosts innerhalb der beauftragten Ziele und außerhalb der
 * Ausschlüsse werden gespeichert (ein Sensor kann keine Daten für fremde Netze einschleusen).
 *
 * Erwartetes Format: hosts[] = {ip, mac?, vendor?, hostname?, os?, services[] = {port, proto, service?, product?, version?}}
 */
class DiscoveryResults
{
    public function apply(SensorJob $job, array $result): array
    {
        $targets = $job->params['targets'] ?? [];
        $exclude = $job->params['exclude'] ?? [];
        $now = now();
        $stats = ['hosts' => 0, 'new_hosts' => 0, 'services' => 0, 'ignored' => 0, 'matched_devices' => 0];

        DB::transaction(function () use ($job, $result, $targets, $exclude, $now, &$stats) {
            foreach (array_slice($result['hosts'] ?? [], 0, 65536) as $h) {
                $ip = $h['ip'] ?? null;
                if (! is_string($ip) || ! filter_var($ip, FILTER_VALIDATE_IP) || ! ScanScope::covered($ip, $targets) || ScanScope::covered($ip, $exclude)) {
                    $stats['ignored']++;

                    continue;
                }
                $mac = Mac::normalize($h['mac'] ?? null);
                $services = collect($h['services'] ?? [])->filter(fn ($s) => is_array($s) && isset($s['port']))
                    ->map(fn ($s) => [
                        'port' => (int) $s['port'], 'proto' => in_array($s['proto'] ?? 'tcp', ['tcp', 'udp'], true) ? $s['proto'] ?? 'tcp' : 'tcp',
                        'service' => self::str($s['service'] ?? null, 40), 'product' => self::str($s['product'] ?? null, 80), 'version' => self::str($s['version'] ?? null, 40),
                    ])->sortBy('port')->values()->take(200)->all();
                $deviceId = $this->matchDevice($job->customer_id, $ip, $mac);

                $host = ScanHost::query()->firstOrNew(['customer_id' => $job->customer_id, 'ip' => $ip]);
                if (! $host->exists) {
                    $host->first_seen_at = $now;
                    $stats['new_hosts']++;
                }
                $host->fill([
                    'site_id' => $job->site_id ?? $host->site_id,
                    'mac_address' => $mac ?? $host->mac_address,
                    'vendor' => self::str($h['vendor'] ?? null, 120) ?? $host->vendor,
                    'hostname' => self::str($h['hostname'] ?? null, 200) ?? $host->hostname,
                    'os' => self::str($h['os'] ?? null, 120) ?? $host->os,
                    'services' => $services,
                    'device_id' => $deviceId,
                    'last_job_id' => $job->id,
                    'last_seen_at' => $now,
                ])->save();
                $stats['hosts']++;
                $stats['services'] += count($services);
                $stats['matched_devices'] += $deviceId ? 1 : 0;
            }
        });

        return $stats;
    }

    /** Abschluss eines Jobs (Ergebnis oder Fehler), Journal und Folgeprüfung */
    public function finish(SensorJob $job, string $status, array $result, ?string $error): SensorJob
    {
        $summary = ['scanner' => self::str($result['scanner'] ?? null, 80), 'command' => self::str($result['command'] ?? null, 500),
            'started_at' => $result['started_at'] ?? null, 'finished_at' => $result['finished_at'] ?? null];
        if ($status === 'done' && $job->type === 'discovery') {
            $summary += $this->apply($job, $result);
        }
        $job->update(['status' => $status, 'result' => array_filter($summary, fn ($v) => $v !== null), 'error' => $error ? mb_substr($error, 0, 5000) : null, 'finished_at' => now()]);

        $targets = implode(', ', $job->params['targets'] ?? []);
        JournalEntry::record($job, $job->customer_id, 'sensor', $status === 'done' ? 'scan_finished' : 'scan_failed', $status === 'done'
            ? "Discovery {$targets}: {$summary['hosts']} Hosts ({$summary['new_hosts']} neu), {$summary['services']} offene Ports"
            : "Discovery {$targets} fehlgeschlagen: ".mb_substr((string) $error, 0, 200));

        if ($status === 'done') {
            NetworkObserved::dispatch($job->customer_id, 'sensor');
        }

        return $job;
    }

    private function matchDevice(string $customerId, string $ip, ?string $mac): ?string
    {
        return Device::query()->where('customer_id', $customerId)
            ->where(fn ($q) => $q->where('mgmt_ip', $ip)->when($mac, fn ($q) => $q->orWhere('mac_address', $mac)))
            ->value('id')
            ?? DevicePort::query()->join('devices', 'devices.id', '=', 'device_ports.device_id')->where('devices.customer_id', $customerId)
                ->where(fn ($q) => $q->where('device_ports.ip', $ip)->orWhere('device_ports.expected_ip', $ip)->when($mac, fn ($q) => $q->orWhere('device_ports.mac_address', $mac)))
                ->value('devices.id');
    }

    private static function str(mixed $value, int $max): ?string
    {
        return is_scalar($value) && trim((string) $value) !== '' ? mb_substr(trim((string) $value), 0, $max) : null;
    }
}
