<?php

namespace Modules\Network\Services;

use Modules\Network\Models\Connection;
use Modules\Network\Models\Device;
use Modules\Network\Models\DevicePort;
use Modules\Network\Models\Location;

/**
 * Netz eines Kunden im Speicher: Geräte, Ports, Verbindungen und Orte, einmal geladen.
 * Grundlage für Trace, Portview und Drift (kein N+1, gleiche Ergebnisse auf SQLite und PostgreSQL).
 */
class NetworkGraph
{
    /** @var array<string, Device> */
    public array $devices = [];

    /** @var array<string, DevicePort> */
    public array $ports = [];

    /** @var array<string, Connection> */
    public array $connections = [];

    /** @var array<string, Location> */
    public array $locations = [];

    /** @var array<string, list<string>> Port → Verbindungen (Ist und Soll) */
    private array $byPort = [];

    private array $pathCache = [];

    public function __construct(public readonly string $customerId) {}

    public static function forCustomer(string $customerId, bool $withObservations = false): self
    {
        $graph = new self($customerId);
        $graph->locations = Location::query()->where('customer_id', $customerId)->get()->keyBy('id')->all();
        $graph->devices = Device::query()->where('customer_id', $customerId)->get()->keyBy('id')->all();
        $ports = DevicePort::query()->whereIn('device_id', array_keys($graph->devices) ?: ['-'])
            ->when($withObservations, fn ($q) => $q->with(['vlans', 'neighbors']))
            ->orderBy('sort')->orderBy('name')->get();
        foreach ($ports as $port) {
            $port->setRelation('device', $graph->devices[$port->device_id]);
            $graph->ports[$port->id] = $port;
        }
        foreach (Connection::query()->where('customer_id', $customerId)->get() as $connection) {
            $graph->addConnection($connection);
        }

        return $graph;
    }

    public function addConnection(Connection $c): void
    {
        $this->connections[$c->id] = $c;
        foreach (array_unique(array_filter([$c->port_a_id, $c->port_b_id, $c->expected_port_a_id, $c->expected_port_b_id])) as $portId) {
            $this->byPort[$portId][] = $c->id;
        }
    }

    /** @return list<Connection> */
    public function connectionsOf(string $portId, bool $preferExpected = true): array
    {
        $result = [];
        foreach ($this->byPort[$portId] ?? [] as $id) {
            $c = $this->connections[$id];
            if (in_array($portId, $c->ends($preferExpected), true)) {
                $result[] = $c;
            }
        }

        return $result;
    }

    public function port(?string $id): ?DevicePort
    {
        return $id ? ($this->ports[$id] ?? null) : null;
    }

    public function isPassthrough(DevicePort $port): bool
    {
        return $port->coupling || in_array($port->device->type, config('network.passthrough_types'), true);
    }

    public function locationPath(?string $locationId): ?string
    {
        if (! $locationId || ! isset($this->locations[$locationId])) {
            return null;
        }
        if (! isset($this->pathCache[$locationId])) {
            $names = [];
            $seen = [];
            for ($id = $locationId; $id && isset($this->locations[$id]) && ! isset($seen[$id]); $id = $this->locations[$id]->parent_id) {
                $seen[$id] = true;
                array_unshift($names, $this->locations[$id]->name);
            }
            $this->pathCache[$locationId] = implode(' / ', $names);
        }

        return $this->pathCache[$locationId];
    }

    /** Ort und alle Unterorte (für Filter „Gebäude/Raum“) */
    public function locationWithDescendants(string $locationId): array
    {
        $ids = [$locationId];
        for ($i = 0; $i < count($ids); $i++) {
            foreach ($this->locations as $l) {
                if ($l->parent_id === $ids[$i] && ! in_array($l->id, $ids, true)) {
                    $ids[] = $l->id;
                }
            }
        }

        return $ids;
    }

    /** Kompakte Darstellung eines Ports für API-Antworten */
    public function portNode(DevicePort $port): array
    {
        $device = $port->device;

        return [
            'id' => $port->id,
            'name' => $port->name,
            'type' => $port->type,
            'mac_address' => $port->mac_address,
            'ip' => $port->ip,
            'oper_status' => $port->oper_status,
            'last_active_on' => $port->last_active_on?->toDateString(),
            'device' => [
                'id' => $device->id,
                'name' => $device->name,
                'type' => $device->type,
                'location_id' => $device->location_id,
                'location' => $this->locationPath($device->location_id),
            ],
        ];
    }

    public static function connectionEdge(Connection $c): array
    {
        return [
            'id' => $c->id,
            'cable_name' => $c->cable_name,
            'cable_type' => $c->cable_type,
            'length_m' => $c->length_m,
            'planned_only' => ! $c->port_a_id && ! $c->port_b_id,
        ];
    }
}
