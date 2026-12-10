<?php

namespace App\Services;

use App\Models\CustomerStat;
use Illuminate\Support\Facades\DB;
use Modules\Customers\Models\Customer;
use Modules\Network\Models\Connection;
use Modules\Network\Models\Device;
use Modules\Network\Models\DevicePort;
use Modules\Network\Models\DevicePortNode;
use Modules\Network\Services\DriftDetector;
use Modules\Network\Services\NetworkGraph;
use Modules\Network\Services\Portview;
use Modules\Security\Models\Finding;

/**
 * Kennzahlen je Kunde (#20): Bestand, Portauslastung, Kettenvollständigkeit, Abweichungen, Befunde, Clients.
 * Liegt modulübergreifend in app/, weil es Netzwerk, Sicherheit und Ist-Daten zusammenführt.
 */
class CustomerStats
{
    /** Zahlen, die täglich gespeichert und als Verlauf gezeigt werden */
    public const SERIES = [
        'devices' => 'Geräte',
        'ports_total' => 'Switch-Ports',
        'ports_active' => 'Ports aktiv',
        'ports_documented' => 'Ports dokumentiert',
        'clients_24h' => 'Clients (24 h)',
        'chain_complete' => 'Vollständige Ketten',
        'chain_total' => 'Ketten in der Portview',
        'drift' => 'Abweichungen',
        'findings_open' => 'Offene Befunde',
        'findings_high' => 'Offene Befunde (hoch/kritisch)',
    ];

    public function __construct(private Customer $customer) {}

    public function compute(): array
    {
        $ports = $this->ports();
        $chain = $this->chain();
        $drift = $this->drift();
        $findings = $this->findings();
        $clients = $this->clients();
        $devices = $this->devices();

        return [
            'generated_at' => now()->toIso8601String(),
            'devices' => $devices,
            'ports' => $ports,
            'chain' => $chain,
            'drift' => $drift,
            'findings' => $findings,
            'clients' => $clients,
            'series' => [
                'devices' => $devices['total'],
                'ports_total' => $ports['total'],
                'ports_active' => $ports['active'],
                'ports_documented' => $ports['documented'],
                'clients_24h' => $clients['last_24h'],
                'chain_complete' => $chain['complete'],
                'chain_total' => $chain['total'],
                'drift' => $drift['total'],
                'findings_open' => $findings['open'],
                'findings_high' => ($findings['by_severity']['critical'] ?? 0) + ($findings['by_severity']['high'] ?? 0),
            ],
        ];
    }

    /** Heutigen Stand speichern (überschreibt den früheren Stand desselben Tages) */
    public function snapshot(?array $stats = null): array
    {
        $stats ??= $this->compute();
        CustomerStat::query()->updateOrCreate(
            ['customer_id' => $this->customer->id, 'day' => now()->toDateString()],
            ['metrics' => $stats['series']],
        );

        return $stats;
    }

    /** @return list<array{day: string, metrics: array}> */
    public function history(int $days): array
    {
        return CustomerStat::query()->where('customer_id', $this->customer->id)
            ->where('day', '>=', now()->subDays($days - 1)->toDateString())
            ->orderBy('day')->get()
            ->map(fn (CustomerStat $s) => ['day' => substr((string) $s->day, 0, 10), 'metrics' => $s->metrics])->all();
    }

    private function devices(): array
    {
        $types = config('network.device_types');
        $byType = Device::query()->where('customer_id', $this->customer->id)
            ->select('type', DB::raw('count(*) as n'))->groupBy('type')->pluck('n', 'type')->map(fn ($n) => (int) $n);
        $byStatus = Device::query()->where('customer_id', $this->customer->id)
            ->select('status', DB::raw('count(*) as n'))->groupBy('status')->pluck('n', 'status')->map(fn ($n) => (int) $n);

        return [
            'total' => $byType->sum(),
            'by_type' => $byType->sortDesc()->map(fn ($n, $type) => ['type' => $type, 'label' => $types[$type] ?? $type, 'count' => $n])->values()->all(),
            'by_status' => $byStatus->all(),
            'without_location' => Device::query()->where('customer_id', $this->customer->id)->whereNull('location_id')->count(),
        ];
    }

    /**
     * Netzwerkports (Kupfer, Glas) an Infrastrukturgeräten. Aktiv = Link laut Ist-Daten,
     * dokumentiert = Teil einer Verbindung, frei = beobachtet, ohne Verbindung und seit X Tagen ohne Link.
     */
    private function ports(): array
    {
        $media = array_merge(config('network.port_media.copper'), config('network.port_media.fiber'));
        $cutoff = now()->subDays((int) config('network.stale_after_days', 14))->toDateString();
        $ports = DevicePort::query()
            ->join('devices', 'devices.id', '=', 'device_ports.device_id')
            ->where('devices.customer_id', $this->customer->id)
            ->whereIn('devices.type', config('network.infrastructure_types'))
            ->whereIn('device_ports.type', $media)
            ->get(['device_ports.id', 'device_ports.oper_status', 'device_ports.observed_at', 'device_ports.last_active_on',
                'devices.id as device_id', 'devices.name as device_name', 'devices.location_id']);

        $documented = $this->connectedPortIds();
        $perDevice = [];
        $totals = ['total' => 0, 'observed' => 0, 'active' => 0, 'documented' => 0, 'free' => 0];
        foreach ($ports as $p) {
            $row = &$perDevice[$p->device_id];
            $row ??= ['id' => $p->device_id, 'name' => $p->device_name, 'location_id' => $p->location_id,
                'total' => 0, 'observed' => 0, 'active' => 0, 'documented' => 0, 'free' => 0];
            $flags = [
                'total' => true,
                'observed' => $p->observed_at !== null,
                'active' => $p->oper_status === 'up',
                'documented' => isset($documented[$p->id]),
            ];
            $flags['free'] = $flags['observed'] && ! $flags['active'] && ! $flags['documented']
                && ($p->last_active_on === null || $p->last_active_on->toDateString() < $cutoff);
            foreach ($flags as $key => $on) {
                if ($on) {
                    $row[$key]++;
                    $totals[$key]++;
                }
            }
            unset($row);
        }

        $locations = DB::table('locations')->whereIn('id', array_filter(array_column($perDevice, 'location_id')))->pluck('name', 'id');
        $perDevice = array_map(fn ($d) => $d + [
            'location' => $locations[$d['location_id']] ?? null,
            'utilization' => $this->utilization($d),
        ], array_values($perDevice));
        usort($perDevice, fn ($a, $b) => [$b['utilization'] ?? -1, $a['name']] <=> [$a['utilization'] ?? -1, $b['name']]);

        return $totals + ['utilization' => $this->utilization($totals), 'per_device' => $perDevice];
    }

    /** Auslastung in Prozent: aktive Ports, solange Ist-Daten da sind, sonst dokumentierte */
    private function utilization(array $c): ?float
    {
        if ($c['total'] === 0) {
            return null;
        }

        return $c['observed'] > 0
            ? round(100 * $c['active'] / $c['observed'], 1)
            : round(100 * $c['documented'] / $c['total'], 1);
    }

    /** @return array<string, true> */
    private function connectedPortIds(): array
    {
        $ids = [];
        Connection::query()->where('customer_id', $this->customer->id)
            ->select('port_a_id', 'port_b_id', 'expected_port_a_id', 'expected_port_b_id')
            ->lazyById(1000)->each(function ($c) use (&$ids) {
                foreach (['port_a_id', 'port_b_id', 'expected_port_a_id', 'expected_port_b_id'] as $col) {
                    if ($c->{$col}) {
                        $ids[$c->{$col}] = true;
                    }
                }
            });

        return $ids;
    }

    private function chain(): array
    {
        $rows = (new Portview(NetworkGraph::forCustomer($this->customer->id)))->rows();
        $counts = array_merge(['complete' => 0, 'partial' => 0, 'unlinked' => 0], array_count_values(array_column($rows, 'state')));

        return $counts + ['total' => count($rows)];
    }

    private function drift(): array
    {
        $items = (new DriftDetector(NetworkGraph::forCustomer($this->customer->id, withObservations: true)))->detect();

        return [
            'total' => count($items),
            'by_severity' => array_count_values(array_column($items, 'severity')),
            'by_class' => array_count_values(array_column($items, 'class')),
        ];
    }

    private function findings(): array
    {
        $open = Finding::query()->where('customer_id', $this->customer->id)->where('status', 'open');
        $bySeverity = (clone $open)->select('severity', DB::raw('count(*) as n'))->groupBy('severity')->pluck('n', 'severity')->map(fn ($n) => (int) $n);
        $bySource = (clone $open)->select('source', DB::raw('count(*) as n'))->groupBy('source')->pluck('n', 'source')->map(fn ($n) => (int) $n);
        $ordered = [];
        foreach (array_keys(Finding::SEVERITIES) as $s) {
            $ordered[$s] = $bySeverity[$s] ?? 0;
        }

        return ['open' => $bySeverity->sum(), 'by_severity' => $ordered, 'by_source' => $bySource->all()];
    }

    private function clients(): array
    {
        $base = fn ($since) => DevicePortNode::query()
            ->join('device_ports', 'device_ports.id', '=', 'device_port_nodes.device_port_id')
            ->join('devices', 'devices.id', '=', 'device_ports.device_id')
            ->where('devices.customer_id', $this->customer->id)
            ->where('device_port_nodes.last_seen_at', '>=', $since)
            ->distinct()->count('device_port_nodes.mac_address');

        return ['last_24h' => $base(now()->subDay()), 'last_7d' => $base(now()->subDays(7))];
    }
}
