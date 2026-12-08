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
use Modules\Sensors\Models\VulnObservation;

/**
 * Ergebnis eines Scan-Jobs (Discovery oder Schwachstellen) übernehmen. Nur Hosts innerhalb der beauftragten Ziele und außerhalb der
 * Ausschlüsse werden gespeichert (ein Sensor kann keine Daten für fremde Netze einschleusen).
 *
 * Erwartetes Format: hosts[] = {ip, mac?, vendor?, hostname?, os?, services[] = {port, proto, service?, product?, version?, cpe[]?}}
 * Schwachstellen-Scan zusätzlich: findings[] = {ip, port?, template, name, severity, cves[]?, matched_at?} (Nuclei)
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
                        'cpe' => self::cpes($s['cpe'] ?? []),
                    ])->map(fn ($s) => array_filter($s, fn ($v) => $v !== []))->sortBy('port')->values()->take(200)->all();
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
            'started_at' => $result['started_at'] ?? null, 'finished_at' => $result['finished_at'] ?? null,
            'warnings' => collect(is_array($result['warnings'] ?? null) ? $result['warnings'] : [])->map(fn ($w) => self::str($w, 500))->filter()->take(10)->values()->all() ?: null];
        if ($status === 'done') {
            $summary += $this->apply($job, $result);
            if ($job->type === 'vulnerability') {
                $summary += $this->applyVulnerabilities($job, $result);
            }
        }
        $job->update(['status' => $status, 'result' => array_filter($summary, fn ($v) => $v !== null), 'error' => $error ? mb_substr($error, 0, 5000) : null, 'finished_at' => now()]);

        $targets = implode(', ', $job->params['targets'] ?? []);
        $label = $job->type === 'vulnerability' ? 'Schwachstellen-Scan' : 'Discovery';
        $message = $status === 'done'
            ? "{$label} {$targets}: {$summary['hosts']} Hosts ({$summary['new_hosts']} neu), {$summary['services']} offene Ports"
                .($job->type === 'vulnerability' ? ", {$summary['versions']} Softwareversionen, {$summary['nuclei_findings']} Nuclei-Treffer" : '')
            : "{$label} {$targets} fehlgeschlagen: ".mb_substr((string) $error, 0, 200);
        JournalEntry::record($job, $job->customer_id, 'sensor', $status === 'done' ? 'scan_finished' : 'scan_failed', $message);

        if ($status === 'done') {
            NetworkObserved::dispatch($job->customer_id, 'sensor');
        }

        return $job;
    }

    /**
     * Stand des Schwachstellen-Scans ersetzen: alle bisherigen Einträge der gescannten Adressen fallen weg
     * (auch für Hosts, die diesmal nicht antworteten), dann CPEs der Dienste und Nuclei-Treffer eintragen.
     */
    public function applyVulnerabilities(SensorJob $job, array $result): array
    {
        $targets = $job->params['targets'] ?? [];
        $exclude = $job->params['exclude'] ?? [];
        $inScope = fn ($ip) => is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP) && ScanScope::covered($ip, $targets) && ! ScanScope::covered($ip, $exclude);
        $now = now();
        $stats = ['versions' => 0, 'nuclei_findings' => 0];
        $base = ['customer_id' => $job->customer_id, 'site_id' => $job->site_id, 'job_id' => $job->id, 'observed_at' => $now];

        DB::transaction(function () use ($job, $result, $inScope, $base, &$stats) {
            $previous = VulnObservation::query()->where('customer_id', $job->customer_id)->distinct()->pluck('ip')->filter($inScope)->values();
            foreach ($previous->chunk(500) as $chunk) {
                VulnObservation::query()->where('customer_id', $job->customer_id)->whereIn('ip', $chunk->all())->delete();
            }

            foreach (array_slice($result['hosts'] ?? [], 0, 65536) as $h) {
                if (! $inScope($h['ip'] ?? null)) {
                    continue;
                }
                foreach (array_slice($h['services'] ?? [], 0, 200) as $s) {
                    foreach (self::cpes($s['cpe'] ?? []) as $cpe) {
                        // Nur Anwendungen mit Version: ohne Version ist ein CVE-Abgleich nicht belastbar
                        if (! preg_match('#^cpe:/a:[^:]+:[^:]+:[^:]+#', $cpe)) {
                            continue;
                        }
                        VulnObservation::create($base + [
                            'ip' => $h['ip'], 'port' => (int) ($s['port'] ?? 0) ?: null, 'proto' => ($s['proto'] ?? 'tcp') === 'udp' ? 'udp' : 'tcp',
                            'kind' => 'cpe', 'cpe' => $cpe, 'product' => self::str($s['product'] ?? null, 80), 'version' => self::str($s['version'] ?? null, 80),
                            'name' => self::str($s['service'] ?? null, 40),
                        ]);
                        $stats['versions']++;
                    }
                }
            }

            foreach (array_slice($result['findings'] ?? [], 0, 5000) as $f) {
                if (! is_array($f) || ! $inScope($f['ip'] ?? null) || ! self::str($f['template'] ?? null, 200)) {
                    continue;
                }
                $cves = collect(is_array($f['cves'] ?? null) ? $f['cves'] : [])->map(fn ($c) => strtoupper(trim((string) $c)))
                    ->filter(fn ($c) => preg_match('/^CVE-\d{4}-\d{4,}$/', $c))->unique()->values()->take(20)->all();
                VulnObservation::create($base + [
                    'ip' => $f['ip'], 'port' => (int) ($f['port'] ?? 0) ?: null, 'proto' => 'tcp', 'kind' => 'nuclei',
                    'template' => self::str($f['template'], 200), 'name' => self::str($f['name'] ?? null, 255) ?? self::str($f['template'], 200),
                    'severity' => in_array($f['severity'] ?? null, ['critical', 'high', 'medium', 'low', 'info'], true) ? $f['severity'] : 'info',
                    'cves' => $cves ?: null, 'matched_at' => self::str($f['matched_at'] ?? null, 500),
                    'data' => array_filter(['description' => self::str($f['description'] ?? null, 1000), 'reference' => self::str($f['reference'] ?? null, 500)]) ?: null,
                ]);
                $stats['nuclei_findings']++;
            }
        });

        return $stats;
    }

    /** CPE-Liste eines Dienstes (nmap liefert 2.2-URIs „cpe:/a:hersteller:produkt:version“) */
    private static function cpes(mixed $value): array
    {
        return collect(is_array($value) ? $value : [$value])
            ->filter(fn ($c) => is_string($c) && preg_match('#^cpe:/[aho]:[^\s]{1,200}$#', $c))
            ->map(fn ($c) => mb_strtolower($c))->unique()->values()->take(5)->all();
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
