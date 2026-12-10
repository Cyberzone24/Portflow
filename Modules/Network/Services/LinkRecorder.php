<?php

namespace Modules\Network\Services;

use App\Support\Mac;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Customers\Models\Customer;
use Modules\Network\Models\Connection;
use Modules\Network\Models\Device;
use Modules\Network\Models\DevicePort;
use Modules\Network\Models\JournalEntry;
use Modules\Network\Models\Location;
use Modules\Network\Support\PortNames;

/**
 * Erfassung „Dose ↔ Patchpanel (↔ Switch) (↔ Endgerät)“ in einem Vorgang.
 * Portierung von DEV api/cli_record_link.php (docs/analyse/03 § 3.1) mit den Korrekturen:
 * - eine Transaktion (B-02), Kundenbezug und nur Räume als Raum (B-20)
 * - force standardmäßig aus, Konflikte → 409 mit Details; dry_run liefert den vollständigen Plan (B-07)
 * - Switch zuerst über Chassis-MAC (stabilster Schlüssel), dann SysName, dann Mgmt-IP
 * - Kabeltyp aus Anfrage, Standort oder Konfiguration (B-19)
 */
class LinkRecorder
{
    private Customer $customer;

    private array $input;

    private string $source;

    private string $cableType;

    /** @var array<string, Location> */
    private array $locations = [];

    /** Konflikte, die ohne force zum Abbruch führen */
    private array $conflicts = [];

    public function record(Customer $customer, array $input, string $source = 'api'): array
    {
        $this->customer = $customer;
        $this->input = $input;
        $this->source = $source;
        $this->conflicts = [];
        $dryRun = (bool) ($input['dry_run'] ?? false);
        $force = (bool) ($input['force'] ?? false);

        $result = null;
        try {
            DB::transaction(function () use (&$result, $dryRun, $force) {
                $result = $this->run();
                if ($this->conflicts && ! $force && ! $dryRun) {
                    throw new LinkException(__('Bestehende Verbindungen würden ersetzt. Mit force=true bestätigen.'), 409, [
                        'conflicts' => $this->conflicts,
                        'plan' => $result,
                    ]);
                }
                if ($dryRun) {
                    throw new DryRunRollback;
                }
            });
        } catch (DryRunRollback) {
            // Plan ist berechnet, alle Änderungen zurückgerollt
        }

        return $result + [
            'dry_run' => $dryRun,
            'conflicts' => $this->conflicts,
            'requires_force' => $this->conflicts !== [] && ! $force,
        ];
    }

    private function run(): array
    {
        $outlet = PortNames::normalizeOutlet(
            (string) ($this->input['outlet_caption'] ?? ''),
            (string) ($this->input['recorded_port'] ?? ''),
            (array) ($this->input['outlet_ports'] ?? []),
        );
        if ($outlet['outlet_caption'] === '' || $outlet['recorded_port'] === '') {
            throw new LinkException(__('Dose fehlt (outlet_caption oder recorded_port).'));
        }

        $this->locations = Location::query()->where('customer_id', $this->customer->id)->get()->keyBy('id')->all();
        $room = $this->resolveRoom();
        $building = $room ? $this->buildingOf($room->id) : null;
        $this->cableType = $this->input['cable_type']
            ?? ($room ? $room->site?->default_cable_type : null)
            ?? config('network.default_cable_type');

        // Patchpanel-Port: erfasster Port, sonst Dosenname
        $patchPort = $this->findPatchPanelPort($outlet['recorded_port'], $room?->id, $building)
            ?? ($outlet['outlet_caption'] !== $outlet['recorded_port'] ? $this->findPatchPanelPort($outlet['outlet_caption'], $room?->id, $building) : null);
        if (! $patchPort) {
            throw new LinkException(__('Kein Patchpanel-Port zu dieser Dose gefunden.'), 404, [
                'outlet_caption' => $outlet['outlet_caption'], 'recorded_port' => $outlet['recorded_port'],
                'building' => $building ? $this->locations[$building]->name : null,
            ]);
        }

        [$outletDevice, $outletCreated, $outletPorts] = $this->ensureOutlet($room, $outlet, $patchPort, $building);
        $outletPort = $outletPorts[PortNames::matchKey($outlet['recorded_port'])];

        // PP ↔ Switch (optional, aus LLDP)
        $switch = $this->resolveSwitchPort((array) ($this->input['lldp'] ?? []), $building);
        $switchResult = null;
        if ($switch) {
            [$connection, $action, $replaced] = $this->upsertConnection(
                $patchPort, $switch['port'],
                fn () => $this->conflictsAt($patchPort, $switch['port'], preserveTypes: config('network.passthrough_types'))
                    ->merge($this->conflictsAt($switch['port'], $patchPort)),
                'switch',
            );
            $this->activate($switch['port'], $switch['port']->device);
            $switchResult = [
                'action' => $action, 'connection_id' => $connection->id,
                'switch' => ['id' => $switch['port']->device->id, 'name' => $switch['port']->device->name],
                'switch_port' => ['id' => $switch['port']->id, 'name' => $switch['port']->name],
                'matched_by' => $switch['matched_by'],
                'replaced' => $replaced,
            ];
        }

        // PP ↔ Dose
        [$link, $linkAction, $linkReplaced] = $this->upsertConnection(
            $patchPort, $outletPort,
            fn () => $this->conflictsAt($patchPort, $outletPort, preserveTypes: config('network.lldp_switch_types'))
                ->merge($this->conflictsAt($outletPort, $patchPort, preserveNonPassthrough: true)),
            'outlet',
        );
        $this->activate($patchPort, $patchPort->device);
        $this->activate($outletPort, $outletDevice);

        // Dose ↔ Endgerät (Ist = Soll)
        $deviceResult = isset($this->input['expected_device']['name']) && trim($this->input['expected_device']['name']) !== ''
            ? $this->linkEndDevice($outletPort, $room, $this->input['expected_device'])
            : null;

        $summary = sprintf('%s ↔ %s (%s)%s%s',
            $patchPort->name, $outletPort->name, $this->label($linkAction),
            $switchResult ? sprintf(', Switch %s %s (%s)', $switchResult['switch']['name'], $switchResult['switch_port']['name'], $this->label($switchResult['action'])) : '',
            $deviceResult ? sprintf(__(', Endgerät %s'), $deviceResult['name']) : '',
        );
        JournalEntry::record($link, $this->customer->id, $this->source, 'link_recorded', __('Erfasst: :summary', ['summary' => $summary]), [
            'room' => $room?->name, 'outlet' => $outlet['outlet_caption'], 'lldp' => $this->input['lldp'] ?? null,
        ]);

        return [
            'summary' => $summary,
            'room' => $room ? ['id' => $room->id, 'name' => $room->name, 'path' => $this->path($room->id)] : null,
            'link' => [
                'action' => $linkAction,
                'connection_id' => $link->id,
                'cable_type' => $link->cable_type,
                'patchpanel' => ['id' => $patchPort->device->id, 'name' => $patchPort->device->name],
                'patchpanel_port' => ['id' => $patchPort->id, 'name' => $patchPort->name],
                'outlet' => ['id' => $outletDevice->id, 'name' => $outletDevice->name, 'created' => $outletCreated],
                'outlet_port' => ['id' => $outletPort->id, 'name' => $outletPort->name],
                'reserved_outlet_ports' => array_values(array_filter($outlet['ports'], fn ($p) => $p !== $outlet['recorded_port'])),
                'replaced' => $linkReplaced,
            ],
            'switch_link' => $switchResult,
            'end_device' => $deviceResult,
        ];
    }

    // --- Raum und Orte -------------------------------------------------------------------------

    private function resolveRoom(): ?Location
    {
        if (! empty($this->input['room_id'])) {
            $room = $this->locations[$this->input['room_id']] ?? null;
            if (! $room || $room->type !== Location::ROOM) {
                throw new LinkException(__('Raum nicht gefunden.'), 404);
            }

            return $room;
        }
        $name = trim((string) ($this->input['room'] ?? ''));
        if ($name === '') {
            return null;
        }
        $rooms = array_values(array_filter($this->locations, fn (Location $l) => $l->type === Location::ROOM
            && mb_strtolower($l->name) === mb_strtolower($name)
            && (empty($this->input['site_id']) || $l->site_id === $this->input['site_id'])));
        if (! $rooms) {
            throw new LinkException(__('Raum „:name“ nicht gefunden.', ['name' => $name]), 404, ['room' => $name]);
        }
        if (count($rooms) > 1) {
            throw new LinkException(__('Raum „:name“ ist nicht eindeutig. Bitte room_id oder site_id angeben.', ['name' => $name]), 409, [
                'candidates' => array_map(fn (Location $l) => ['id' => $l->id, 'path' => $this->path($l->id)], $rooms),
            ]);
        }

        return $rooms[0];
    }

    /** Kette vom Ort aufwärts bis einschließlich Gebäude (DEV cli_load_location_chain) */
    private function chain(?string $locationId): array
    {
        $chain = [];
        $seen = [];
        for ($id = $locationId; $id && isset($this->locations[$id]) && ! isset($seen[$id]); $id = $this->locations[$id]->parent_id) {
            $seen[$id] = true;
            $chain[] = $id;
            if ($this->locations[$id]->type === Location::BUILDING) {
                break;
            }
        }

        return $chain;
    }

    private function buildingOf(?string $locationId): ?string
    {
        foreach ($this->chain($locationId) as $id) {
            if ($this->locations[$id]->type === Location::BUILDING) {
                return $id;
            }
        }

        return null;
    }

    private function path(string $locationId): string
    {
        $names = [];
        $seen = [];
        for ($id = $locationId; $id && isset($this->locations[$id]) && ! isset($seen[$id]); $id = $this->locations[$id]->parent_id) {
            $seen[$id] = true;
            array_unshift($names, $this->locations[$id]->name);
        }

        return implode(' / ', $names);
    }

    /**
     * Nähe zweier Orte (kleiner = näher), null = außerhalb des Gebäudes (DEV cli_location_match_score).
     */
    private function score(?string $reference, ?string $candidate, ?string $building): ?int
    {
        $inBuilding = fn () => $building === null || $this->buildingOf($candidate) === $building;
        $candidateChain = $this->chain($candidate);
        if (! $candidateChain) {
            return $inBuilding() ? 1000 : null;
        }
        $referenceDepth = array_flip($this->chain($reference));
        foreach ($candidateChain as $depth => $id) {
            if (isset($referenceDepth[$id])) {
                return max($referenceDepth[$id], $depth);
            }
        }

        return $inBuilding() ? 1000 : null;
    }

    /**
     * Besten Kandidaten nach Ortsnähe wählen; bei Gleichstand bevorzugt ohne bestehende Dose
     * (DEV cli_pick_best_location_row).
     *
     * @param  iterable<DevicePort>  $ports
     */
    private function pickNearest(iterable $ports, ?string $reference, ?string $building, bool $preferWithoutOutlet = false): ?DevicePort
    {
        $best = null;
        $bestScore = null;
        $bestHasOutlet = true;
        foreach ($ports as $port) {
            $score = $this->score($reference, $port->device->location_id, $building);
            if ($score === null) {
                continue;
            }
            $hasOutlet = $preferWithoutOutlet && $this->outletBehind($port) !== null;
            if ($best === null || $score < $bestScore || ($score === $bestScore && $bestHasOutlet && ! $hasOutlet)) {
                [$best, $bestScore, $bestHasOutlet] = [$port, $score, $hasOutlet];
            }
        }

        return $best;
    }

    // --- Patchpanel und Dose -------------------------------------------------------------------

    /** @return Collection<int, DevicePort> */
    private function portsOfType(array $types, string $name): Collection
    {
        $key = PortNames::matchKey($name);

        return DevicePort::query()
            ->whereHas('device', fn ($q) => $q->where('customer_id', $this->customer->id)->whereIn('type', $types))
            ->with('device')->get()
            ->filter(fn (DevicePort $p) => PortNames::matchKey($p->name) === $key)
            ->values();
    }

    private function findPatchPanelPort(string $name, ?string $roomId, ?string $building): ?DevicePort
    {
        $candidates = $this->portsOfType(['patchpanel'], $name);
        if ($candidates->isEmpty()) {
            return null;
        }

        return $this->pickNearest($candidates, $roomId, $building, preferWithoutOutlet: true);
    }

    /** Dose, die am Patchpanel-Port hängt (Ist-Verbindung) */
    private function outletBehind(DevicePort $patchPort): ?DevicePort
    {
        foreach ($this->actualConnections($patchPort) as $c) {
            $other = DevicePort::with('device')->find($c->otherEnd($patchPort->id, false));
            if ($other && $other->device->type === 'net_outlet') {
                return $other;
            }
        }

        return null;
    }

    /** @return array{0: Device, 1: bool, 2: array<string, DevicePort>} */
    private function ensureOutlet(?Location $room, array $outlet, DevicePort $patchPort, ?string $building): array
    {
        $device = null;
        foreach ($outlet['ports'] as $name) {
            $candidates = $this->portsOfType(['net_outlet'], $name);
            if ($candidates->isNotEmpty() && ($hit = $this->pickNearest($candidates, $room?->id, $building) ?? ($building ? null : $candidates->first()))) {
                $device = $hit->device;
                break;
            }
        }
        $device ??= $this->outletBehind($patchPort)?->device;

        $created = false;
        if (! $device) {
            if (! $room) {
                throw new LinkException(__('Die Dose existiert noch nicht. Bitte den Raum angeben.'));
            }
            $device = Device::create([
                'customer_id' => $this->customer->id, 'site_id' => $room->site_id, 'location_id' => $room->id,
                'name' => $outlet['outlet_caption'], 'type' => 'net_outlet', 'source' => $this->source,
            ]);
            $created = true;
        } else {
            $device->fill(array_filter([
                'location_id' => $room?->id, 'site_id' => $room?->site_id, 'name' => $outlet['outlet_caption'], 'status' => 'active',
            ]))->save();
        }

        $ports = [];
        foreach ($device->ports()->get() as $port) {
            $ports[PortNames::matchKey($port->name)] ??= $port;
        }
        $sort = count($ports);
        foreach ($outlet['ports'] as $name) {
            $key = PortNames::matchKey($name);
            if (! isset($ports[$key])) {
                $ports[$key] = $device->ports()->create(['name' => $name, 'type' => 'rj45', 'sort' => ++$sort]);
            }
            $ports[$key]->setRelation('device', $device);
        }

        return [$device, $created, $ports];
    }

    // --- Switch aus LLDP -----------------------------------------------------------------------

    private function resolveSwitchPort(array $lldp, ?string $building): ?array
    {
        $sysName = trim((string) ($lldp['sys_name'] ?? ''));
        $mgmt = trim((string) ($lldp['mgmt_address'] ?? ''));
        $chassis = Mac::normalize($lldp['chassis_id'] ?? null);
        $portId = trim((string) ($lldp['port_id'] ?? ''));
        $portDesc = trim((string) ($lldp['port_desc'] ?? ''));
        if ($sysName === '' && $mgmt === '' && ! $chassis && $portId === '' && $portDesc === '') {
            return null;
        }
        if ($sysName === '' && $mgmt === '' && ! $chassis) {
            throw new LinkException(__('LLDP: sys_name, mgmt_address oder chassis_id fehlt.'));
        }
        if ($portId === '' && $portDesc === '') {
            throw new LinkException(__('LLDP: port_id oder port_desc fehlt.'));
        }

        $switches = Device::query()->where('customer_id', $this->customer->id)->whereIn('type', config('network.lldp_switch_types'));
        $preferBuilding = function ($devices) use ($building) {
            $devices = $devices->values();
            if ($building) {
                foreach ($devices as $d) {
                    if ($this->buildingOf($d->location_id) === $building) {
                        return $d;
                    }
                }
            }

            return $devices->first();
        };

        $switch = null;
        $matchedBy = null;
        if ($chassis) {
            $switch = $preferBuilding((clone $switches)->where(fn ($q) => $q->where('mac_address', $chassis)
                ->orWhereHas('ports', fn ($p) => $p->where('mac_address', $chassis)))->get());
            $matchedBy = $switch ? 'chassis_mac' : null;
        }
        if (! $switch && $sysName !== '') {
            $switch = $preferBuilding((clone $switches)->whereRaw('LOWER(name) = ?', [mb_strtolower($sysName)])->get());
            $matchedBy = $switch ? 'sys_name' : null;
        }
        if (! $switch && $mgmt !== '') {
            $switch = $preferBuilding((clone $switches)->where(fn ($q) => $q->where('mgmt_ip', $mgmt)
                ->orWhereHas('ports', fn ($p) => $p->where('ip', $mgmt)))->get());
            $matchedBy = $switch ? 'mgmt_ip' : null;
        }
        if (! $switch) {
            throw new LinkException(__('Switch aus LLDP nicht gefunden.'), 404, ['lldp' => $lldp]);
        }

        // Stack: Member nach Unit („X/Y/Z“ → Unit X) zuerst durchsuchen
        $members = $switch->stackMembers()->get();
        $byUnit = [];
        foreach ($members as $m) {
            if ($unit = $m->unitNumber()) {
                $byUnit[$unit] = $m;
            }
        }
        $candidates = array_values(array_unique(array_filter([$portId, $portDesc, preg_replace('/^[A-Za-z]+/', '', $portId)], fn ($v) => trim((string) $v) !== '')));
        $search = [];
        foreach ($candidates as $c) {
            if (preg_match('/(\d+)\s*\/\s*\d+\s*\/\s*\d+/', $c, $m) && isset($byUnit[(int) $m[1]])) {
                $search[$byUnit[(int) $m[1]]->id] = $byUnit[(int) $m[1]];
            }
        }
        $search[$switch->id] ??= $switch;
        foreach ($members as $m) {
            $search[$m->id] ??= $m;
        }

        // exakt (Groß/Klein egal), dann eindeutiger Teiltreffer
        foreach ($candidates as $c) {
            foreach ($search as $device) {
                $port = $device->ports()->whereRaw('LOWER(name) = ?', [mb_strtolower($c)])->first();
                if ($port) {
                    return ['port' => $port->setRelation('device', $device), 'matched_by' => $matchedBy];
                }
            }
        }
        foreach ($candidates as $c) {
            foreach ($search as $device) {
                $hits = $device->ports()->whereRaw('LOWER(name) LIKE ?', ['%'.mb_strtolower($c).'%'])->limit(2)->get();
                if ($hits->count() === 1) {
                    return ['port' => $hits->first()->setRelation('device', $device), 'matched_by' => $matchedBy];
                }
            }
        }

        throw new LinkException(__('Switch-Port aus LLDP nicht gefunden.'), 404, [
            'switch' => $switch->name, 'searched' => array_map(fn ($d) => $d->name, array_values($search)), 'tried' => $candidates,
        ]);
    }

    // --- Verbindungen --------------------------------------------------------------------------

    /** @return Collection<int, Connection> Ist-Verbindungen eines Ports */
    private function actualConnections(DevicePort $port): Collection
    {
        return Connection::query()->where('customer_id', $this->customer->id)
            ->where(fn ($q) => $q->where('port_a_id', $port->id)->orWhere('port_b_id', $port->id))->get();
    }

    /**
     * Konflikte am Port: andere Ist-Verbindungen als zu $keep (DEV cli_collect_port_conflicts).
     * preserveTypes: Gegenstellen dieser Gerätetypen bleiben (das andere Bein der Durchreiche).
     * preserveNonPassthrough: Verbindungen zu Endgeräten bleiben.
     */
    private function conflictsAt(DevicePort $port, DevicePort $keep, array $preserveTypes = [], bool $preserveNonPassthrough = false): Collection
    {
        return $this->actualConnections($port)->filter(function (Connection $c) use ($port, $keep, $preserveTypes, $preserveNonPassthrough) {
            $otherId = $c->otherEnd($port->id, false);
            if ($otherId === $keep->id) {
                return false;
            }
            $otherType = $otherId ? DevicePort::with('device')->find($otherId)?->device->type : null;
            if ($otherType && $preserveNonPassthrough && ! in_array($otherType, config('network.passthrough_types'), true)) {
                return false;
            }

            return ! ($otherType && in_array($otherType, $preserveTypes, true));
        });
    }

    /** @return array{0: Connection, 1: string, 2: list<array>} */
    private function upsertConnection(DevicePort $a, DevicePort $b, callable $conflicts, string $kind, bool $alsoExpected = false): array
    {
        $existing = Connection::query()->where('customer_id', $this->customer->id)
            ->where(fn ($q) => $q->where(fn ($x) => $x->where('port_a_id', $a->id)->where('port_b_id', $b->id))
                ->orWhere(fn ($x) => $x->where('port_a_id', $b->id)->where('port_b_id', $a->id)))
            ->first();
        if ($existing) {
            if ($alsoExpected) {
                $existing->update(['expected_port_a_id' => $existing->port_a_id, 'expected_port_b_id' => $existing->port_b_id, 'status' => 'active']);
            }

            return [$existing, 'matched', []];
        }

        $replaced = [];
        foreach ($conflicts()->unique('id') as $conflict) {
            $replaced[] = $this->describe($conflict, $kind);
            $conflict->delete();
        }
        $this->conflicts = [...$this->conflicts, ...$replaced];

        $connection = Connection::create([
            'customer_id' => $this->customer->id,
            'port_a_id' => $a->id, 'port_b_id' => $b->id,
            'expected_port_a_id' => $alsoExpected ? $a->id : null, 'expected_port_b_id' => $alsoExpected ? $b->id : null,
            'cable_type' => $this->cableType, 'source' => $this->source,
        ]);

        return [$connection, $replaced ? 'replaced' : 'created', $replaced];
    }

    private function describe(Connection $c, string $kind): array
    {
        $end = function (?string $id) {
            $p = $id ? DevicePort::with('device')->find($id) : null;

            return $p ? $p->device->name.' '.$p->name : null;
        };

        return [
            'kind' => $kind, 'connection_id' => $c->id,
            'between' => array_values(array_filter([$end($c->port_a_id ?? $c->expected_port_a_id), $end($c->port_b_id ?? $c->expected_port_b_id)])),
        ];
    }

    // --- Endgerät ------------------------------------------------------------------------------

    private const GENERIC_NAMES = [
        'notebook', 'desktop', 'thinclient', 'telefon', 'phone', 'drucker', 'printer', 'accesspoint', 'server', 'switch',
        'router', 'firewall', 'loadbalancer', 'storage', 'sensor', 'ups', 'usv', 'pdu', 'device', 'geraet', 'gerät',
    ];

    private function linkEndDevice(DevicePort $outletPort, ?Location $room, array $spec): array
    {
        $name = trim($spec['name']);
        $type = $spec['type'] ?? 'notebook';
        $mac = Mac::normalize($spec['mac'] ?? null);

        [$device, $port] = $this->reusableEndDevice($outletPort, $name, $type, $room, $mac);
        $created = false;
        if (! $device) {
            $device = Device::create([
                'customer_id' => $this->customer->id, 'site_id' => $room?->site_id, 'location_id' => $room?->id,
                'name' => $name, 'type' => $type, 'mac_address' => $mac, 'source' => $this->source,
            ]);
            $created = true;
        } else {
            $device->fill(array_filter(['location_id' => $room?->id, 'site_id' => $room?->site_id, 'type' => $type, 'name' => $name, 'status' => 'active']))->save();
        }
        $port ??= $device->ports()->first() ?? $device->ports()->create(['name' => 'eth0', 'type' => 'rj45', 'sort' => 1]);
        if ($mac) {
            $port->update(['mac_address' => $mac]);
        }
        $port->setRelation('device', $device);

        // Bestehende Endgeräte-Verbindungen an Dose bzw. Gerät (Ist oder Soll) ersetzen
        $conflicts = fn () => Connection::query()->where('customer_id', $this->customer->id)
            ->where(fn ($q) => $q->whereIn('port_a_id', [$outletPort->id, $port->id])->orWhereIn('port_b_id', [$outletPort->id, $port->id])
                ->orWhereIn('expected_port_a_id', [$outletPort->id, $port->id])->orWhereIn('expected_port_b_id', [$outletPort->id, $port->id]))
            ->get()
            ->reject(fn (Connection $c) => $c->involvesPort($outletPort->id) && $c->involvesPort($port->id))
            ->filter(fn (Connection $c) => collect([$c->port_a_id, $c->port_b_id, $c->expected_port_a_id, $c->expected_port_b_id])
                ->filter()->map(fn ($id) => DevicePort::with('device')->find($id)?->device)
                ->contains(fn ($d) => $d && ! $d->isPassthrough()));

        $existing = Connection::query()->where('customer_id', $this->customer->id)->get()
            ->first(fn (Connection $c) => $c->involvesPort($outletPort->id) && $c->involvesPort($port->id));
        if ($existing) {
            $existing->update(['port_a_id' => $outletPort->id, 'port_b_id' => $port->id, 'expected_port_a_id' => $outletPort->id, 'expected_port_b_id' => $port->id]);
            [$connection, $action, $replaced] = [$existing, 'matched', []];
        } else {
            [$connection, $action, $replaced] = $this->upsertConnection($outletPort, $port, $conflicts, 'end_device', alsoExpected: true);
        }
        $this->activate($port, $device);

        return [
            'id' => $device->id, 'name' => $device->name, 'created' => $created, 'port_id' => $port->id,
            'connection_id' => $connection->id, 'action' => $action, 'replaced' => $replaced,
        ];
    }

    /** DEV cli_find_reusable_expected_device: an der Dose → per MAC → per Name (nicht generisch) */
    private function reusableEndDevice(DevicePort $outletPort, string $name, string $type, ?Location $room, ?string $mac): array
    {
        foreach (Connection::query()->where('customer_id', $this->customer->id)->get() as $c) {
            if (! $c->involvesPort($outletPort->id)) {
                continue;
            }
            foreach ([$c->port_a_id, $c->port_b_id, $c->expected_port_a_id, $c->expected_port_b_id] as $id) {
                $p = $id && $id !== $outletPort->id ? DevicePort::with('device')->find($id) : null;
                if ($p && ! $p->device->isPassthrough()) {
                    return [$p->device, $p];
                }
            }
        }

        if ($mac) {
            $ports = DevicePort::query()->where('mac_address', $mac)
                ->whereHas('device', fn ($q) => $q->where('customer_id', $this->customer->id))->with('device')->get();
            $hit = $ports->first(fn ($p) => $room && $p->device->location_id === $room->id) ?? $ports->first();
            if ($hit) {
                return [$hit->device, $hit];
            }
            $device = Device::query()->where('customer_id', $this->customer->id)->where('mac_address', $mac)->first();
            if ($device) {
                return [$device, null];
            }
        }

        if (in_array(mb_strtolower($name), [...self::GENERIC_NAMES, mb_strtolower($type)], true)) {
            return [null, null];
        }
        $devices = Device::query()->where('customer_id', $this->customer->id)->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->get();
        $device = $devices->first(fn ($d) => $room && $d->location_id === $room->id) ?? ($devices->count() === 1 ? $devices->first() : null);

        return [$device, null];
    }

    // --- Hilfen --------------------------------------------------------------------------------

    private function activate(DevicePort $port, Device $device): void
    {
        if ($port->status !== 'active') {
            $port->update(['status' => 'active']);
        }
        if ($device->status !== 'active') {
            $device->update(['status' => 'active']);
        }
    }

    private function label(string $action): string
    {
        return ['matched' => 'bestand', 'created' => 'neu', 'replaced' => 'ersetzt'][$action] ?? $action;
    }
}
