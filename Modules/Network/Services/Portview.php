<?php

namespace Modules\Network\Services;

use Modules\Network\Models\DevicePort;

/**
 * Portview: Ketten Switch ↔ Patchpanel ↔ Dose ↔ Endgerät, serverseitig aus dem Trace berechnet
 * (DEV includes/core/portview_chains.php). Neu: Teilketten (Patchpanel nur mit Switch, B-12),
 * nicht angeschlossene Dosen, Filter und Paging (B-13, #28, #60).
 */
class Portview
{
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

        $q = mb_strtolower(trim((string) ($filter['q'] ?? '')));
        if ($q !== '') {
            $rows = array_values(array_filter($rows, fn ($r) => str_contains(mb_strtolower(json_encode([
                $r['outlet']['name'] ?? null, $r['outlet']['device']['name'] ?? null, $r['outlet']['device']['location'] ?? null,
                $r['patchpanel']['name'] ?? null, $r['patchpanel']['device']['name'] ?? null,
                $r['switch']['name'] ?? null, $r['switch']['device']['name'] ?? null,
                $r['end_device']['device']['name'] ?? null, $r['end_device']['mac_address'] ?? null,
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

        usort($rows, fn ($a, $b) => strnatcasecmp(
            ($a['outlet']['device']['location'] ?? $a['patchpanel']['device']['name'] ?? '').' '.($a['outlet']['name'] ?? $a['patchpanel']['name'] ?? ''),
            ($b['outlet']['device']['location'] ?? $b['patchpanel']['device']['name'] ?? '').' '.($b['outlet']['name'] ?? $b['patchpanel']['name'] ?? ''),
        ));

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
