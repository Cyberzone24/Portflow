<?php

namespace Modules\Network\Services;

use Modules\Network\Models\DevicePort;
use Modules\Network\Models\DevicePortNode;
use Modules\Network\Models\DevicePortVlan;

/**
 * Portview: Ketten Switch ↔ Patchpanel ↔ Dose ↔ Endgerät, serverseitig aus dem Trace berechnet
 * (DEV includes/core/portview_chains.php). Neu: Teilketten (Patchpanel nur mit Switch, B-12),
 * nicht angeschlossene Dosen, Filter und Paging (B-13, #28, #60).
 */
class Portview
{
    /** Sortierschlüssel der Oberfläche (#60) */
    public const SORTS = ['location', 'patchpanel', 'switch', 'vlan', 'end_device', 'state'];

    public function __construct(private NetworkGraph $graph) {}

    /** @return list<array> */
    public function rows(array $filter = []): array
    {
        // Standard nur RJ45 (#28); Medium (copper/fiber) fasst mehrere Porttypen zusammen
        $portType = $filter['port_type'] ?? 'rj45';
        $portTypes = config("network.port_media.{$portType}") ?? [$portType];
        $locations = isset($filter['location_id']) ? array_flip($this->graph->locationWithDescendants($filter['location_id'])) : null;
        $trace = new CableTrace($this->graph);
        $rows = [];
        $covered = [];

        $matchesFilter = function (DevicePort $port) use ($portType, $portTypes, $locations, $filter) {
            $d = $port->device;

            return ($portType === 'all' || in_array($port->type, $portTypes, true))
                && ($locations === null || isset($locations[$d->location_id]))
                && (empty($filter['site_id']) || $d->site_id === $filter['site_id']);
        };

        // 1. Ausgehend von Dosenports
        foreach ($this->graph->ports as $port) {
            if ($port->device->type !== 'net_outlet' || ! $matchesFilter($port)) {
                continue;
            }
            $row = $this->emptyRow();
            $row['outlet'] = $this->graph->portNode($port);
            foreach ($trace->fromPort($port->id)['branches'] as $branch) {
                $this->classify($branch, $row, $covered);
            }
            $rows[] = $this->finish($row);
        }

        // 2. Patchpanel-Ports ohne Dose (Teilketten)
        foreach ($this->graph->ports as $port) {
            if ($port->device->type !== 'patchpanel' || isset($covered[$port->id]) || ! $matchesFilter($port)) {
                continue;
            }
            $result = $trace->fromPort($port->id);
            if (! $result['branches']) {
                continue;
            }
            $row = $this->emptyRow();
            $row['patchpanel'] = $this->graph->portNode($port);
            foreach ($result['branches'] as $branch) {
                $this->classify($branch, $row, $covered);
            }
            $rows[] = $this->finish($row);
        }

        $rows = $this->enrich($rows);

        $q = mb_strtolower(trim((string) ($filter['q'] ?? '')));
        if ($q !== '') {
            $rows = array_values(array_filter($rows, fn ($r) => str_contains(mb_strtolower(json_encode([
                $r['outlet']['name'] ?? null, $r['outlet']['device']['name'] ?? null, $r['outlet']['device']['location'] ?? null,
                $r['patchpanel']['name'] ?? null, $r['patchpanel']['device']['name'] ?? null,
                $r['switch']['name'] ?? null, $r['switch']['device']['name'] ?? null,
                $r['end_device']['device']['name'] ?? null, $r['end_device']['mac_address'] ?? null, $r['end_device']['ip'] ?? null,
                ...array_map(fn ($c) => [$c['mac_address'], $c['ip'], $c['hostname']], $r['clients']),
            ], JSON_UNESCAPED_UNICODE)), $q)));
        }
        if (! empty($filter['state'])) {
            $rows = array_values(array_filter($rows, fn ($r) => $r['state'] === $filter['state']));
        }
        if (! empty($filter['cable_type'])) {
            $wanted = mb_strtolower($filter['cable_type']);
            $rows = array_values(array_filter($rows, fn ($r) => $wanted === '-'
                ? $r['cable_types'] === []
                : in_array($wanted, array_map('mb_strtolower', $r['cable_types']), true)));
        }

        return $this->sort($rows, $filter['sort'] ?? 'location', ($filter['order'] ?? 'asc') === 'desc');
    }

    /**
     * Sortieren; Zeilen ohne Wert (z. B. ohne Switch) stehen immer am Ende, danach gilt die Standardreihenfolge
     * Ort/Dose. Gleiche Schlüssel bilden in der Oberfläche eine Gruppe.
     */
    public function sort(array $rows, string $by, bool $desc = false): array
    {
        $location = fn ($r) => ($r['outlet']['device']['location'] ?? $r['patchpanel']['device']['name'] ?? '').' '.($r['outlet']['name'] ?? $r['patchpanel']['name'] ?? '');
        $key = match ($by) {
            'patchpanel' => fn ($r) => isset($r['patchpanel']) ? sprintf('%s %08d %s', $r['patchpanel']['device']['name'], $r['patchpanel']['sort'], $r['patchpanel']['name']) : null,
            'switch' => fn ($r) => isset($r['switch']) ? sprintf('%s %08d %s', $r['switch']['device']['name'], $r['switch']['sort'], $r['switch']['name']) : null,
            'vlan' => fn ($r) => isset($r['switch']['vlan']) ? sprintf('%05d', $r['switch']['vlan']) : null,
            'end_device' => fn ($r) => $r['end_device']['device']['name'] ?? $r['clients'][0]['hostname'] ?? $r['clients'][0]['mac_address'] ?? null,
            'state' => fn ($r) => (string) array_search($r['state'], ['complete', 'partial', 'unlinked'], true),
            default => $location,
        };
        usort($rows, function ($a, $b) use ($key, $location, $desc) {
            [$ka, $kb] = [$key($a), $key($b)];
            if (($ka === null) !== ($kb === null)) {
                return $ka === null ? 1 : -1;
            }
            $cmp = $ka === null ? 0 : strnatcasecmp($ka, $kb);

            return ($desc ? -$cmp : $cmp) ?: strnatcasecmp($location($a), $location($b));
        });

        return $rows;
    }

    /**
     * Switch-Port mit VLANs (Ist vor Soll), Speed, Status und PoE; dazu die am Switch-Port gesehenen Clients
     * (MAC, IP, Hostname), damit auch Ketten ohne dokumentiertes Endgerät zeigen, was dort steckt (#60).
     */
    private function enrich(array $rows): array
    {
        $switchIds = array_values(array_unique(array_filter(array_map(fn ($r) => $r['switch']['id'] ?? null, $rows))));
        $vlans = collect();
        $nodes = collect();
        foreach (array_chunk($switchIds, 500) as $chunk) {
            $vlans = $vlans->concat(DevicePortVlan::query()->whereIn('device_port_id', $chunk)->orderBy('vlan')->get());
            $nodes = $nodes->concat(DevicePortNode::query()->whereIn('device_port_id', $chunk)->latest('last_seen_at')->get());
        }
        $vlans = $vlans->groupBy('device_port_id');
        $nodes = $nodes->groupBy('device_port_id');

        foreach ($rows as &$row) {
            foreach (['patchpanel', 'switch'] as $part) {
                if (isset($row[$part])) {
                    $row[$part]['sort'] = $this->graph->ports[$row[$part]['id']]->sort ?? 0;
                }
            }
            $row['clients'] = [];
            $row['clients_count'] = 0;
            if (! isset($row['switch'])) {
                continue;
            }
            $id = $row['switch']['id'];
            $port = $this->graph->ports[$id] ?? null;
            $all = $vlans->get($id, collect());
            $observed = $all->where('is_expected', false);
            $expected = $all->where('is_expected', true);
            $shown = $observed->isNotEmpty() ? $observed : $expected;
            $signature = fn ($set) => $set->map(fn ($v) => $v->vlan.($v->tagged ? 't' : 'u'))->sort()->values()->all();
            $row['switch'] += [
                'vlan' => $shown->firstWhere('tagged', false)?->vlan,
                'tagged' => $shown->where('tagged', true)->pluck('vlan')->values()->all(),
                'vlan_source' => $shown->isEmpty() ? null : ($observed->isNotEmpty() ? 'observed' : 'expected'),
                'vlan_mismatch' => $observed->isNotEmpty() && $expected->isNotEmpty() && $signature($observed) !== $signature($expected),
                'speed' => $port?->speed,
                'admin_status' => $port?->admin_status,
                'poe' => (bool) $port?->poe,
                'poe_power_w' => $port?->poe_power_w,
            ];
            $seen = $nodes->get($id, collect());
            $row['clients_count'] = $seen->count();
            $row['clients'] = $seen->take(3)->map(fn ($n) => [
                'mac_address' => $n->mac_address, 'ip' => $n->ip, 'hostname' => $n->hostname, 'vlan' => $n->vlan,
                'last_seen_at' => $n->last_seen_at?->toIso8601String(),
            ])->values()->all();
        }
        unset($row);

        return $rows;
    }

    private function emptyRow(): array
    {
        return ['outlet' => null, 'patchpanel' => null, 'switch' => null, 'end_device' => null, 'cables' => [], 'stops' => []];
    }

    /** Ast einsortieren: Richtung Infrastruktur (über Patchpanel bzw. zu Switch) oder Richtung Endgerät */
    private function classify(array $branch, array &$row, array &$covered): void
    {
        $endpoint = CableTrace::endpoint($branch);
        $upstream = false;
        foreach ($branch as $hop) {
            $row['cables'][] = $hop['cable'];
            if (! empty($hop['stop'])) {
                $row['stops'][] = $hop['stop'];
            }
            $type = $hop['port']['device']['type'] ?? null;
            if ($type === 'patchpanel') {
                $upstream = true;
                $row['patchpanel'] ??= $hop['port'];
                $covered[$hop['port']['id']] = true;
            }
            if ($type === 'net_outlet') {
                $row['outlet'] ??= $hop['port'];
            }
        }
        if ($endpoint && in_array($endpoint['device']['type'], config('network.infrastructure_types'), true)) {
            $upstream = true;
        }
        if ($endpoint) {
            if ($upstream) {
                $row['switch'] ??= $endpoint;
            } else {
                $row['end_device'] ??= $endpoint;
            }
        }
    }

    private function finish(array $row): array
    {
        $row['state'] = match (true) {
            $row['outlet'] && ! $row['patchpanel'] && ! $row['end_device'] => 'unlinked',
            $row['outlet'] && $row['patchpanel'] && $row['switch'] => 'complete',
            default => 'partial',
        };
        $row['cable_types'] = array_values(array_unique(array_filter(array_column($row['cables'], 'cable_type'))));
        $row['planned_only'] = $row['cables'] && ! array_filter($row['cables'], fn ($c) => ! $c['planned_only']);
        $row['stops'] = array_values(array_unique($row['stops']));
        unset($row['cables']);

        return $row;
    }
}
