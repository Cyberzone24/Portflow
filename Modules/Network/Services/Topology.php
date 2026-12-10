<?php

namespace Modules\Network\Services;

use Illuminate\Support\Collection;
use Modules\Network\Models\Device;
use Modules\Network\Models\DevicePort;
use Modules\Network\Models\Location;

/**
 * Topologie als Raster (#54): Knoten = aktive Geräte, Kanten = dokumentierte Kabelwege (auch über Patchfelder) und LLDP/UniFi-Nachbarn.
 * Das Layout ist deterministisch: Ebenen per Breitensuche ab Router/Firewall, Reihenfolge nach Uplink-Port, ganzzahlige Rasterpositionen.
 * Kein Kräfte- oder Zufallslayout: gleiche Daten ergeben immer dasselbe Bild.
 */
class Topology
{
    /** Typen, die als Wurzel (oberste Ebene) dienen */
    private const ROOT_TYPES = ['router', 'gateway', 'firewall'];

    /** Rang für die Wahl der Wurzel und die Reihenfolge innerhalb einer Ebene */
    private const RANK = ['router' => 0, 'gateway' => 0, 'firewall' => 1, 'switch' => 2, 'access_point' => 3];

    /** Weder Knoten noch Endgerät */
    private const IGNORED = ['blindpanel', 'pdu', 'ups'];

    /** Spalten eines Endgeräte-Blocks unter einem Switch */
    private const ENDPOINT_COLUMNS = 3;

    private NetworkGraph $graph;

    /** @var array<string, array> */
    private array $nodes = [];

    /** @var array<string, array> */
    private array $links = [];

    /** @var array<string, array<string, true>> Endgeräte je Knoten (für die Anzahl, wenn Endgeräte ausgeblendet sind) */
    private array $endpointsOf = [];

    public function build(string $customerId, ?string $siteId = null, bool $withEndpoints = false, bool $withUnknown = false): array
    {
        $this->graph = NetworkGraph::forCustomer($customerId, true);
        $this->nodes = $this->links = $this->endpointsOf = [];

        $this->documentedLinks($withEndpoints);
        $this->observedLinks($withEndpoints, $withUnknown);
        $this->filterSite($siteId);
        foreach ($this->graph->devices as $device) {
            if ($this->isInfra($device) && (! $siteId || $device->site_id === $siteId)) {
                $this->node($device);
            }
        }

        $links = array_values(array_map(fn ($l) => $this->finishLink($l), $this->links));
        $layout = $this->layout();

        $nodes = collect($this->nodes)->map(fn ($n) => $n + [
            'endpoints' => count($this->endpointsOf[$n['id']] ?? []),
            'grid' => $layout['tree'][$n['id']],
            'location_grid' => $layout['location'][$n['id']],
        ])->sortBy(fn ($n) => [$n['grid']['y'], $n['grid']['x']])->values()->all();

        return [
            'nodes' => $nodes,
            'links' => $links,
            'rows' => $layout['rows'],
            'groups' => $layout['groups'],
            'size' => $layout['size'],
            'location_size' => $layout['location_size'],
            'counts' => [
                'nodes' => count($nodes), 'links' => count($links),
                'states' => collect($links)->countBy('state')->all(),
            ],
        ];
    }

    // --- Kanten

    /** Kabelverfolgung ab jedem Port eines aktiven Geräts bis zum Endpunkt (Soll vor Ist) */
    private function documentedLinks(bool $withEndpoints): void
    {
        $trace = new CableTrace($this->graph);
        foreach ($this->graph->ports as $port) {
            $device = $port->device;
            if (! $this->isInfra($device) || $port->coupling) {
                continue;
            }
            foreach ($trace->fromPort($port->id)['branches'] as $branch) {
                $end = CableTrace::endpoint($branch);
                $remotePort = $end ? $this->graph->port($end['id']) : null;
                if (! $remotePort || $remotePort->device_id === $device->id) {
                    continue;
                }
                $remote = $remotePort->device;
                if (! $this->isInfra($remote)) {
                    if (! $this->isEndpoint($remote)) {
                        continue;
                    }
                    $this->endpointsOf[$device->id][$remote->id] = true;
                    if (! $withEndpoints) {
                        continue;
                    }
                }
                $link = &$this->link($port, $remotePort);
                $link['documented'] = true;
                $link['path_from'] = $device->id;
                $hops = array_slice($branch, 0, -1);
                $link['path'] = array_values(array_map(fn ($h) => trim(($h['port']['device']['name'] ?? '?').' '.($h['port']['name'] ?? '')), $hops));
                $link['cable_types'] = array_values(array_unique(array_filter(array_map(fn ($h) => $h['cable']['cable_type'] ?? null, $branch))));
                $link['planned'] = collect($branch)->contains(fn ($h) => ! empty($h['cable']['planned_only']));
                unset($link);
            }
        }
    }

    /** LLDP- bzw. UniFi-Nachbarn aktiver Geräte */
    private function observedLinks(bool $withEndpoints, bool $withUnknown): void
    {
        $resolver = NeighborResolver::forGraph($this->graph);
        foreach ($this->graph->ports as $port) {
            if (! $this->isInfra($port->device)) {
                continue;
            }
            foreach ($port->neighbors as $n) {
                [$remote, $remotePort] = $resolver->resolve($n);
                if ($remote && $remote->id === $port->device_id) {
                    continue;
                }
                if (! $remote) {
                    if (! $withUnknown) {
                        continue;
                    }
                    $label = $n->remote_sys_name ?: ($n->remote_chassis_id ?: __('unbekannt'));
                    $ghostId = 'lldp:'.substr(sha1(mb_strtolower($n->remote_chassis_id ?: $label)), 0, 16);
                    $this->nodes[$ghostId] ??= [
                        'id' => $ghostId, 'kind' => 'unknown', 'name' => $label, 'type' => 'unknown', 'type_label' => __('Unbekannt (LLDP)'),
                        'manufacturer' => null, 'model' => null, 'mgmt_ip' => $n->remote_mgmt_ip, 'location' => null, 'location_id' => null,
                        'site_id' => $port->device->site_id, 'stack_group' => null, 'outside_site' => false,
                    ];
                    $link = &$this->linkTo($port, $ghostId, $n->remote_port_id ?: $n->remote_port_desc);
                } elseif (! $this->isInfra($remote)) {
                    if ($this->isEndpoint($remote)) {
                        $this->endpointsOf[$port->device_id][$remote->id] = true;
                    }
                    if (! $withEndpoints || ! $this->isEndpoint($remote)) {
                        continue;
                    }
                    $link = &$this->observedLink($port, $remote, $remotePort, $n->remote_port_id);
                } else {
                    $link = &$this->observedLink($port, $remote, $remotePort, $n->remote_port_id);
                }
                $link['observed'] = true;
                $link['sources'] = array_values(array_unique([...$link['sources'], $n->source ?: 'lldp']));
                $link['last_seen_at'] = max($link['last_seen_at'] ?? '', $n->last_seen_at?->toIso8601String() ?? '') ?: null;
                unset($link);
            }
        }
    }

    /** Gemeldeter Nachbar: bestehende Kante (auch ohne aufgelösten Port) wiederverwenden */
    private function &observedLink(DevicePort $port, Device $remote, ?DevicePort $remotePort, ?string $remotePortName): array
    {
        if ($remotePort) {
            $link = &$this->link($port, $remotePort);

            return $link;
        }
        foreach ($this->links as $key => $l) {
            if (($l['a']['port']['id'] ?? null) === $port->id && $l['b']['device_id'] === $remote->id
                || ($l['b']['port']['id'] ?? null) === $port->id && $l['a']['device_id'] === $remote->id) {
                return $this->links[$key];
            }
        }
        $this->node($remote);
        $link = &$this->linkTo($port, $remote->id, $remotePortName);

        return $link;
    }

    private function &link(DevicePort $a, DevicePort $b): array
    {
        // Feste Richtung: kleinere Port-ID zuerst, damit beide Seiten dieselbe Kante treffen
        [$a, $b] = strcmp($a->id, $b->id) <= 0 ? [$a, $b] : [$b, $a];
        $key = "{$a->id}|{$b->id}";
        if (! isset($this->links[$key])) {
            $this->node($a->device);
            $this->node($b->device);
            $this->links[$key] = $this->newLink($key, ['device_id' => $a->device_id, 'port' => $this->portInfo($a)], ['device_id' => $b->device_id, 'port' => $this->portInfo($b)]);
        }

        return $this->links[$key];
    }

    /** Kante zu einem Knoten ohne bekannten Port (Port nur als Name aus LLDP) */
    private function &linkTo(DevicePort $port, string $nodeId, ?string $remotePortName): array
    {
        $key = "{$port->id}|{$nodeId}";
        if (! isset($this->links[$key])) {
            $this->node($port->device);
            $this->links[$key] = $this->newLink($key, ['device_id' => $port->device_id, 'port' => $this->portInfo($port)],
                ['device_id' => $nodeId, 'port' => $remotePortName ? ['id' => null, 'name' => $remotePortName] : null]);
        }

        return $this->links[$key];
    }

    private function newLink(string $key, array $a, array $b): array
    {
        return ['id' => $key, 'a' => $a, 'b' => $b, 'documented' => false, 'observed' => false, 'sources' => [], 'path' => [], 'cable_types' => [], 'planned' => false, 'mismatch' => false];
    }

    /** Status, Medium und Geschwindigkeit; Abweichung, wenn ein Port dokumentiert woandershin führt als gemeldet */
    private function finishLink(array $link): array
    {
        if ($link['documented'] && ! $link['observed']) {
            foreach ([$link['a']['port']['id'] ?? null, $link['b']['port']['id'] ?? null] as $portId) {
                if ($portId && collect($this->links)->contains(fn ($o) => $o['observed'] && ! $o['documented']
                    && (($o['a']['port']['id'] ?? null) === $portId || ($o['b']['port']['id'] ?? null) === $portId))) {
                    $link['mismatch'] = true;
                }
            }
        }
        $link['state'] = match (true) {
            $link['documented'] && $link['observed'] => 'ok',
            $link['mismatch'] => 'mismatch',
            $link['documented'] => 'documented',
            default => 'observed',
        };
        $media = array_filter([$link['a']['port']['medium'] ?? null, $link['b']['port']['medium'] ?? null]);
        $cable = mb_strtolower(implode(' ', $link['cable_types']));
        $link['medium'] = in_array('fiber', $media, true) || preg_match('/om\d|os\d|lwl|fiber|faser|glas/', $cable) ? 'fiber'
            : (in_array('copper', $media, true) || $cable !== '' ? 'copper' : null);
        $speeds = array_filter([$link['a']['port']['speed'] ?? null, $link['b']['port']['speed'] ?? null]);
        $link['speed'] = $speeds ? min($speeds) : null;

        return $link;
    }

    private function portInfo(DevicePort $p): array
    {
        $observed = $p->vlans->where('is_expected', false);
        $vlans = $observed->isNotEmpty() ? $observed : $p->vlans->where('is_expected', true);
        $medium = null;
        foreach (config('network.port_media', []) as $key => $types) {
            if (in_array($p->type, $types, true)) {
                $medium = $key;
            }
        }

        return [
            'id' => $p->id, 'name' => $p->name, 'observed_name' => $p->observed_name, 'type' => $p->type, 'medium' => $medium,
            'speed' => $p->speed ?: $p->expected_speed, 'oper_status' => $p->oper_status,
            'vlans' => ['untagged' => $vlans->where('tagged', false)->pluck('vlan')->values()->all(), 'tagged' => $vlans->where('tagged', true)->pluck('vlan')->values()->all(),
                'source' => $observed->isNotEmpty() ? 'observed' : ($vlans->isNotEmpty() ? 'expected' : null)],
            'sort' => $p->sort,
        ];
    }

    // --- Knoten

    private function node(Device $d): void
    {
        $this->nodes[$d->id] ??= [
            'id' => $d->id, 'kind' => $this->isInfra($d) ? 'device' : 'endpoint', 'name' => $d->name, 'type' => $d->type,
            'type_label' => config("network.device_types.{$d->type}", $d->type), 'manufacturer' => $d->manufacturer, 'model' => $d->model,
            'mgmt_ip' => $d->mgmt_ip, 'location' => $this->graph->locationPath($d->location_id), 'location_id' => $d->location_id,
            'site_id' => $d->site_id, 'stack_group' => $d->stack_group, 'outside_site' => false,
        ];
    }

    /** Standortfilter: Kanten mit mindestens einem Ende am Standort; Gegenstellen außerhalb bleiben als Hinweis */
    private function filterSite(?string $siteId): void
    {
        if (! $siteId) {
            return;
        }
        $inSite = fn (string $id) => ($this->nodes[$id]['site_id'] ?? null) === $siteId;
        $this->links = array_filter($this->links, fn ($l) => $inSite($l['a']['device_id']) || $inSite($l['b']['device_id']));
        $keep = [];
        foreach ($this->links as $l) {
            $keep[$l['a']['device_id']] = $keep[$l['b']['device_id']] = true;
        }
        $this->nodes = array_filter($this->nodes, fn ($n) => isset($keep[$n['id']]) || $inSite($n['id']));
        foreach ($this->nodes as $id => $n) {
            $this->nodes[$id]['outside_site'] = ! $inSite($id);
        }
    }

    private function isInfra(Device $d): bool
    {
        return in_array($d->type, config('network.infrastructure_types', []), true);
    }

    private function isEndpoint(Device $d): bool
    {
        return ! $this->isInfra($d) && ! in_array($d->type, [...config('network.passthrough_types', []), ...self::IGNORED], true);
    }

    // --- Layout

    /**
     * Baum-Raster: Ebene = Abstand zur Wurzel (Breitensuche), Kinder in der Reihenfolge der Uplink-Ports am Elternknoten,
     * Elternknoten mittig über seinen Kindern, Endgeräte als Block unter ihrem Switch. Ohne Verbindung: eigener Block darunter.
     * Standort-Raster: Spalten je Raum (bzw. Ort), Zeilen wie im Baum.
     */
    private function layout(): array
    {
        $ids = array_keys($this->nodes);
        $name = fn (string $id) => mb_strtolower($this->nodes[$id]['name']);
        $rank = fn (string $id) => $this->nodes[$id]['kind'] === 'device' ? (self::RANK[$this->nodes[$id]['type']] ?? 3) : 4;

        // Nachbarn je Knoten, sortiert nach eigenem Port (Reihenfolge am Gerät), dann Name
        $adj = array_fill_keys($ids, []);
        foreach ($this->links as $l) {
            [$a, $b] = [$l['a']['device_id'], $l['b']['device_id']];
            if (! isset($adj[$a], $adj[$b])) {
                continue;
            }
            $adj[$a][$b] = min($adj[$a][$b] ?? PHP_INT_MAX, $this->portOrder($l['a']['port']));
            $adj[$b][$a] = min($adj[$b][$a] ?? PHP_INT_MAX, $this->portOrder($l['b']['port']));
        }
        foreach ($adj as $id => $neighbors) {
            uksort($neighbors, fn ($x, $y) => [$neighbors[$x], $rank($x), $name($x)] <=> [$neighbors[$y], $rank($y), $name($y)]);
            $adj[$id] = array_keys($neighbors);
        }

        // Breitensuche: zuerst ab allen Routern/Firewalls, dann je weiterer Komponente ab dem ranghöchsten Gerät
        $level = $parent = [];
        $roots = [];
        $order = $ids;
        usort($order, fn ($x, $y) => [$rank($x), -count($adj[$x]), $name($x)] <=> [$rank($y), -count($adj[$y]), $name($y)]);
        $components = [];
        $levelZeroIsRouter = false;
        // Wurzel: die ranghöchsten Router-Typen (Router vor Firewall), damit eine Firewall hinter dem Router eine Ebene tiefer steht
        $rootCandidates = array_values(array_filter($order, fn ($id) => $adj[$id] && in_array($this->nodes[$id]['type'], self::ROOT_TYPES, true)
            && $this->nodes[$id]['kind'] === 'device'));
        $topRank = $rootCandidates ? min(array_map($rank, $rootCandidates)) : null;
        $start = array_values(array_filter($rootCandidates, fn ($id) => $rank($id) === $topRank));
        $levelZeroIsRouter = $start !== [];
        while (true) {
            if (! $start) {
                $next = collect($order)->first(fn ($id) => ! isset($level[$id]) && $adj[$id] && $this->nodes[$id]['kind'] !== 'endpoint' && $this->nodes[$id]['kind'] !== 'unknown')
                    ?? collect($order)->first(fn ($id) => ! isset($level[$id]) && $adj[$id]);
                if (! $next) {
                    break;
                }
                $start = [$next];
            }
            $queue = [];
            // Teilnetze ohne Router beginnen in der Core-Zeile, wenn es oben Router/Firewalls gibt
            $offset = $components && ! in_array($this->nodes[$start[0]]['type'], self::ROOT_TYPES, true) && $levelZeroIsRouter ? 1 : 0;
            foreach ($start as $id) {
                if (! isset($level[$id])) {
                    $level[$id] = $offset;
                    $parent[$id] = null;
                    $queue[] = $id;
                }
            }
            $components[] = $queue;
            for ($i = 0; $i < count($queue); $i++) {
                $current = $queue[$i];
                // Endgeräte und Unbekannte sind Blätter: über sie geht es nicht weiter
                if ($this->nodes[$current]['kind'] !== 'device' && $level[$current] > 0) {
                    continue;
                }
                foreach ($adj[$current] as $next) {
                    if (! isset($level[$next])) {
                        $level[$next] = $level[$current] + 1;
                        $parent[$next] = $current;
                        $queue[] = $next;
                    }
                }
            }
            $start = [];
        }

        $children = [];
        foreach ($parent as $id => $p) {
            if ($p !== null) {
                $children[$p][] = $id; // Reihenfolge der Breitensuche = Reihenfolge der Ports am Elternknoten
            }
        }

        // Baum-Raster
        $tree = [];
        $cursor = 0;
        $place = function (string $id, int $x0) use (&$place, &$tree, $children, $level): int {
            $kids = $children[$id] ?? [];
            $devices = array_values(array_filter($kids, fn ($k) => $this->nodes[$k]['kind'] === 'device'));
            $leaves = array_values(array_filter($kids, fn ($k) => $this->nodes[$k]['kind'] !== 'device'));
            $cursor = $x0;
            $xs = [];
            foreach ($devices as $k) {
                $cursor += $place($k, $cursor);
                $xs[] = $tree[$k]['x'];
            }
            if ($leaves) {
                $cols = min(count($leaves), self::ENDPOINT_COLUMNS);
                foreach ($leaves as $i => $k) {
                    $tree[$k] = ['x' => $cursor + $i % $cols, 'y' => $level[$id] + 1 + intdiv($i, $cols)];
                }
                $xs[] = $cursor;
                $xs[] = $cursor + $cols - 1;
                $cursor += $cols;
            }
            $tree[$id] = ['x' => $xs ? intdiv(min($xs) + max($xs), 2) : $x0, 'y' => $level[$id]];

            return max(1, $cursor - $x0);
        };
        foreach ($components as $rootsOfComponent) {
            foreach ($rootsOfComponent as $root) {
                $cursor += $place($root, $cursor);
            }
            $cursor++; // eine Spalte Abstand zwischen Komponenten
        }
        $width = max(1, $cursor - 1);
        $maxY = $tree ? max(array_column($tree, 'y')) : -1;

        // Ohne Verbindung: Block unter dem Baum, zeilenweise nach Rang und Name
        $isolated = array_values(array_filter($order, fn ($id) => ! isset($tree[$id])));
        $wrap = max(6, $width);
        $isolatedRow = $maxY + ($tree ? 2 : 0);
        foreach ($isolated as $i => $id) {
            $tree[$id] = ['x' => $i % $wrap, 'y' => $isolatedRow + intdiv($i, $wrap)];
            $level[$id] = null;
        }
        $width = max($width, $isolated ? min(count($isolated), $wrap) : 0);
        $height = $tree ? max(array_column($tree, 'y')) + 1 : 0;

        return [
            'tree' => $tree,
            'rows' => $this->rowLabels($tree, $level, $isolated ? $isolatedRow : null),
            'size' => ['columns' => $width, 'rows' => $height],
            ...$this->locationLayout($tree, $level),
        ];
    }

    private function portOrder(?array $port): int
    {
        return $port && isset($port['sort']) ? (int) $port['sort'] : PHP_INT_MAX - 1;
    }

    /** Bezeichnung der Zeilen: Router/Firewall, Core, Distribution, Access, Access Points, Endgeräte */
    private function rowLabels(array $tree, array $level, ?int $isolatedRow): array
    {
        $byRow = [];
        foreach ($tree as $id => $pos) {
            $byRow[$pos['y']][] = $id;
        }
        ksort($byRow);
        $switchRows = [];
        foreach ($byRow as $y => $ids) {
            $types = collect($ids)->filter(fn ($id) => $this->nodes[$id]['kind'] === 'device')->map(fn ($id) => $this->nodes[$id]['type']);
            if ($types->contains('switch') && ($isolatedRow === null || $y < $isolatedRow)) {
                $switchRows[] = $y;
            }
        }
        // Erste Switch-Zeile = Core; danach Distribution, wenn die meisten Switches der Zeile weitere Switches versorgen, sonst Access
        $feedsSwitches = [];
        foreach ($this->links as $l) {
            foreach ([[$l['a']['device_id'], $l['b']['device_id']], [$l['b']['device_id'], $l['a']['device_id']]] as [$from, $to]) {
                if (isset($tree[$from], $tree[$to]) && $tree[$to]['y'] > $tree[$from]['y'] && ($this->nodes[$to]['type'] ?? null) === 'switch' && $this->nodes[$to]['kind'] === 'device') {
                    $feedsSwitches[$from] = true;
                }
            }
        }
        $names = [];
        foreach ($switchRows as $i => $y) {
            $switches = collect($byRow[$y])->filter(fn ($id) => $this->nodes[$id]['type'] === 'switch' && $this->nodes[$id]['kind'] === 'device');
            $distribution = $switches->filter(fn ($id) => isset($feedsSwitches[$id]))->count() * 2 > $switches->count();
            $names[] = count($switchRows) === 1 ? 'Switches' : ($i === 0 ? 'Core' : ($distribution ? 'Distribution' : 'Access'));
        }
        $rows = [];
        foreach ($byRow as $y => $ids) {
            $nodes = collect($ids)->map(fn ($id) => $this->nodes[$id]);
            $label = match (true) {
                $isolatedRow !== null && $y >= $isolatedRow => $y === $isolatedRow ? __('Ohne Verbindung') : '',
                in_array($y, $switchRows, true) => $names[array_search($y, $switchRows, true)].($nodes->contains('type', 'access_point') ? ' + APs' : ''),
                $nodes->every(fn ($n) => $n['kind'] === 'device' && in_array($n['type'], ['router', 'gateway'], true)) => 'Router',
                $nodes->every(fn ($n) => $n['kind'] === 'device' && $n['type'] === 'firewall') => 'Firewall',
                $nodes->every(fn ($n) => $n['kind'] === 'device' && in_array($n['type'], self::ROOT_TYPES, true)) => __('Router / Firewall'),
                $nodes->every(fn ($n) => $n['type'] === 'access_point') => __('Access Points'),
                $nodes->every(fn ($n) => $n['kind'] !== 'device') => __('Endgeräte'),
                default => __('Ebene :n', ['n' => $y + 1]),
            };
            $rows[] = ['y' => $y, 'label' => $label];
        }

        return $rows;
    }

    /** Spalten je Raum (Racks zählen zu ihrem Raum), Zeilen wie im Baum; Reihenfolge in der Zeile wie im Baum */
    private function locationLayout(array $tree, array $level): array
    {
        $groupOf = function (array $node): array {
            $id = $node['location_id'];
            $seen = [];
            while ($id && isset($this->graph->locations[$id]) && ! isset($seen[$id])) {
                $seen[$id] = true;
                $loc = $this->graph->locations[$id];
                if ($loc->type !== Location::RACK) {
                    return [$id, $this->graph->locationPath($id)];
                }
                $id = $loc->parent_id;
            }

            return $node['location_id'] ? [$node['location_id'], $this->graph->locationPath($node['location_id'])] : ['', __('Ohne Ort')];
        };
        // Räume in der Reihenfolge des Netzes: zuerst der Raum mit dem obersten Gerät, dann nach Uplink-Reihenfolge
        $groups = collect($this->nodes)->groupBy(fn ($n) => $groupOf($n)[0])
            ->sortBy(fn (Collection $g, $key) => [$key === '' ? 1 : 0, $g->min(fn ($n) => $tree[$n['id']]['y'] * 10000 + $tree[$n['id']]['x']), mb_strtolower($groupOf($g->first())[1])]);

        $positions = [];
        $result = [];
        $x0 = 0;
        $infraRows = collect($tree)->filter(fn ($p, $id) => $this->nodes[$id]['kind'] === 'device' && $level[$id] !== null)->max('y') ?? -1;
        foreach ($groups as $key => $members) {
            // Aktive Geräte nach Ebene; Endgeräte, Unbekannte und Geräte ohne Verbindung darunter, umbrochen
            $rows = [];
            $rest = [];
            foreach ($members->sortBy(fn ($n) => [$tree[$n['id']]['y'], $tree[$n['id']]['x']]) as $n) {
                if ($n['kind'] === 'device' && $level[$n['id']] !== null) {
                    $rows[$tree[$n['id']]['y']][] = $n['id'];
                } else {
                    $rest[] = $n['id'];
                }
            }
            $width = max(1, $rows ? max(array_map('count', $rows)) : 1, min(count($rest), self::ENDPOINT_COLUMNS));
            foreach ($rows as $y => $ids) {
                foreach ($ids as $i => $id) {
                    $positions[$id] = ['x' => $x0 + $i, 'y' => $y];
                }
            }
            foreach ($rest as $i => $id) {
                $positions[$id] = ['x' => $x0 + $i % $width, 'y' => $infraRows + 1 + intdiv($i, $width)];
            }
            $result[] = ['id' => $key ?: null, 'label' => $groupOf($members->first())[1], 'x' => $x0, 'width' => $width];
            $x0 += $width + 1;
        }

        return [
            'location' => $positions,
            'groups' => $result,
            'location_size' => ['columns' => max(1, $x0 - 1), 'rows' => $positions ? max(array_column($positions, 'y')) + 1 : 0],
        ];
    }
}
