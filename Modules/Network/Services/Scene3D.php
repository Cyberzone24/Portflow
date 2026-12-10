<?php

namespace Modules\Network\Services;

use Illuminate\Support\Collection;
use Modules\Network\Models\Connection;
use Modules\Network\Models\Device;
use Modules\Network\Models\DevicePort;
use Modules\Network\Models\Location;

/**
 * Daten für die 3D-Ansicht eines Raums oder Racks (#74): Racks mit Lage und Maßen, eingebaute Geräte,
 * Kabel mit Medium sowie Gewicht und Leistung je Rack, je Phase und je Einspeisung (USV/PDU).
 *
 * Maße in cm, Ursprung ist die linke vordere Raumecke. Racks ohne Lage stehen in einer Reihe (auto_position).
 */
class Scene3D
{
    public const HE_CM = 4.445;

    private const RACK_DEFAULT = ['width_cm' => 60, 'depth_cm' => 100];

    private const FEED_TYPES = ['pdu', 'ups'];

    /** @var Collection<string, Device> */
    private Collection $devices;

    /** @var array<string, list<string>> Gerät → speisende USV/PDU */
    private array $feeds = [];

    public function build(Location $location): array
    {
        $racks = $location->type === Location::RACK
            ? collect([$location])
            : Location::query()->where('parent_id', $location->id)->where('type', Location::RACK)->orderBy('name')->get();

        $this->devices = Device::query()->whereIn('location_id', $racks->pluck('id'))->withCount('ports')->get()->keyBy('id');
        $ports = DevicePort::query()->whereIn('device_id', $this->devices->keys())->get(['id', 'device_id', 'name', 'type'])->keyBy('id');
        $connections = $ports->isEmpty() ? collect() : Connection::query()
            ->where(fn ($q) => $q->whereIn('port_a_id', $ports->keys())->orWhereIn('port_b_id', $ports->keys())
                ->orWhereIn('expected_port_a_id', $ports->keys())->orWhereIn('expected_port_b_id', $ports->keys()))
            ->with(['portA.device.location', 'portB.device.location', 'expectedPortA.device.location', 'expectedPortB.device.location'])
            ->get();

        $cables = $connections->map(fn (Connection $c) => $this->cable($c))->filter()->values();
        $this->feeds = $this->feeds($cables);
        $rackData = $this->layout($racks)->map(fn (array $r) => $r + $this->rackLoad($r['id'], $this->feeds));

        return [
            'location' => ['id' => $location->id, 'customer_id' => $location->customer_id, 'name' => $location->name, 'type' => $location->type, 'path' => $location->path()],
            'room' => $this->roomSize($location, $rackData),
            'racks' => $rackData->values(),
            'cables' => $cables,
            'feeds' => $this->feedLoad($this->feeds),
        ];
    }

    /** Racks mit Maßen; fehlende Lage → Reihe entlang x mit 20 cm Abstand */
    private function layout(Collection $racks): Collection
    {
        $nextX = 50;

        return $racks->map(function (Location $r) use (&$nextX) {
            $devices = $this->devices->where('location_id', $r->id);
            $top = (int) $devices->max(fn (Device $d) => $d->rack_position ? $d->rack_position + ($d->rack_units ?: 1) - 1 : 0);
            $units = $r->rack_units ?: max(42, $top);
            $width = $r->width_cm ?: self::RACK_DEFAULT['width_cm'];
            $auto = $r->pos_x_cm === null || $r->pos_y_cm === null;
            $x = $auto ? $nextX : $r->pos_x_cm;
            $nextX = max($nextX, $x + $width + 20);

            [$placed, $unplaced] = $devices->partition(fn (Device $d) => $d->rack_position !== null);

            return [
                'id' => $r->id,
                'name' => $r->name,
                'units' => $units,
                'width_cm' => $width,
                'depth_cm' => $r->depth_cm ?: self::RACK_DEFAULT['depth_cm'],
                'height_cm' => round($units * self::HE_CM + 10, 1),
                'x_cm' => $x,
                'y_cm' => $auto ? 50 : $r->pos_y_cm,
                'rotation' => $r->rotation ?? 0,
                'auto_position' => $auto,
                'max_load_kg' => $r->max_load_kg,
                'devices' => $placed->sortByDesc('rack_position')->values()->map(fn (Device $d) => $this->deviceRow($d)),
                'unplaced' => $unplaced->sortBy('name')->values()->map(fn (Device $d) => $this->deviceRow($d)),
            ];
        });
    }

    private function deviceRow(Device $d): array
    {
        return $d->only(['id', 'name', 'type', 'status', 'manufacturer', 'model', 'rack_position', 'phase']) + [
            'rack_units' => $d->rack_units ?: 1,
            'weight_kg' => $d->weight_kg !== null ? (float) $d->weight_kg : null,
            'power_w' => $d->power_w,
            'phases' => in_array($d->type, self::FEED_TYPES, true) ? array_filter([$d->phase]) : $this->phasesOf($d, $this->feeds),
            'ports_count' => $d->ports_count,
        ];
    }

    /** Kabel mit beiden Enden; Ist vor Soll. Enden außerhalb der Szene werden benannt, aber nicht gezeichnet. */
    private function cable(Connection $c): ?array
    {
        $planned = ! $c->port_a_id && ! $c->port_b_id;
        [$a, $b] = $planned ? [$c->expectedPortA, $c->expectedPortB] : [$c->portA, $c->portB];
        if (! $a && ! $b) {
            return null;
        }
        $types = array_filter([$a?->type, $b?->type]);
        $media = config('network.port_media');
        $medium = collect(['power', 'fiber', 'copper'])->first(fn ($m) => array_intersect($types, $media[$m]) !== []) ?? 'copper';

        return [
            'id' => $c->id,
            'name' => $c->cable_name,
            'cable_type' => $c->cable_type,
            'medium' => $medium,
            'planned' => $planned,
            'drift' => ! $planned && ($c->expected_port_a_id || $c->expected_port_b_id)
                && [$c->port_a_id, $c->port_b_id] != [$c->expected_port_a_id, $c->expected_port_b_id]
                && [$c->port_a_id, $c->port_b_id] != [$c->expected_port_b_id, $c->expected_port_a_id],
            'a' => $this->end($a),
            'b' => $this->end($b),
        ];
    }

    private function end(?DevicePort $port): ?array
    {
        if (! $port) {
            return null;
        }
        $inScene = $this->devices->has($port->device_id);

        return [
            'port_id' => $port->id,
            'port' => $port->name,
            'port_type' => $port->type,
            'device_id' => $port->device_id,
            'device' => $port->device->name,
            'device_type' => $port->device->type,
            'rack_id' => $inScene ? $port->device->location_id : null,
            'outside' => $inScene ? null : ($port->device->location?->path() ?? __('ohne Ort')),
        ];
    }

    /**
     * Einspeisung je Gerät über Stromkabel zu USV/PDU: Gerät → Liste der speisenden Geräte.
     *
     * @return array<string, list<string>>
     */
    private function feeds(Collection $cables): array
    {
        $fed = [];
        foreach ($cables->where('medium', 'power') as $cable) {
            foreach ([['a', 'b'], ['b', 'a']] as [$self, $other]) {
                $s = $cable[$self];
                $o = $cable[$other];
                if ($s && $o && in_array($o['device_type'], self::FEED_TYPES, true) && ! in_array($s['device_type'], self::FEED_TYPES, true)) {
                    $fed[$s['device_id']][] = $o['device_id'];
                }
            }
        }

        return array_map('array_unique', $fed);
    }

    /** Phasen, aus denen ein Gerät gespeist wird (über das Kabel, sonst eigene Angabe) */
    private function phasesOf(Device $d, array $feeds): array
    {
        $phases = [];
        foreach ($feeds[$d->id] ?? [] as $feedId) {
            $phases[] = $this->devices->get($feedId)?->phase ?? Device::query()->whereKey($feedId)->value('phase');
        }
        $phases = array_values(array_unique(array_filter($phases)));
        if ($phases === [] && $d->phase) {
            $phases = [$d->phase];
        }
        // Dreiphasig: Last gleichmäßig auf L1–L3
        $expanded = [];
        foreach ($phases as $p) {
            array_push($expanded, ...($p === '3P' ? ['L1', 'L2', 'L3'] : [$p]));
        }

        return array_values(array_unique($expanded));
    }

    private function rackLoad(string $rackId, array $feeds): array
    {
        $devices = $this->devices->where('location_id', $rackId);
        $byPhase = ['L1' => 0.0, 'L2' => 0.0, 'L3' => 0.0, 'unknown' => 0.0];
        foreach ($devices as $d) {
            if (! $d->power_w || in_array($d->type, self::FEED_TYPES, true)) {
                continue;
            }
            $phases = $this->phasesOf($d, $feeds);
            if ($phases === []) {
                $byPhase['unknown'] += $d->power_w;

                continue;
            }
            foreach ($phases as $p) {
                $byPhase[$p] += $d->power_w / count($phases);
            }
        }

        return [
            'load_kg' => round((float) $devices->sum('weight_kg'), 1),
            'power_w' => (int) round(array_sum($byPhase)),
            'power_by_phase' => array_map(fn ($w) => (int) round($w), $byPhase),
        ];
    }

    /** Last je USV/PDU: Summe der gespeisten Geräte (redundant gespeiste Geräte anteilig) */
    private function feedLoad(array $feeds): array
    {
        $load = [];
        foreach ($feeds as $deviceId => $feedIds) {
            $d = $this->devices->get($deviceId);
            if (! $d?->power_w) {
                continue;
            }
            foreach ($feedIds as $f) {
                $load[$f] = ($load[$f] ?? 0) + $d->power_w / count($feedIds);
            }
        }
        $feedDevices = $this->devices->filter(fn (Device $d) => in_array($d->type, self::FEED_TYPES, true));

        return $feedDevices->values()->map(fn (Device $d) => [
            'device_id' => $d->id, 'name' => $d->name, 'type' => $d->type, 'phase' => $d->phase,
            'rack_id' => $d->location_id, 'load_w' => (int) round($load[$d->id] ?? 0),
            'devices' => count(array_filter($feeds, fn ($ids) => in_array($d->id, $ids, true))),
        ])->all();
    }

    /** Raumgröße: eingetragen, sonst aus der Fläche (quadratisch) bzw. den Racks plus Rand */
    private function roomSize(Location $location, Collection $racks): array
    {
        $room = $location->type === Location::ROOM ? $location : null;
        $extentX = (int) $racks->max(fn ($r) => $r['x_cm'] + max($r['width_cm'], $r['depth_cm']));
        $extentY = (int) $racks->max(fn ($r) => $r['y_cm'] + max($r['width_cm'], $r['depth_cm']));
        $side = $room?->floor_area_m2 ? (int) round(sqrt($room->floor_area_m2) * 100) : null;

        return [
            'width_cm' => $room?->width_cm ?: max($side ?? 0, $extentX + 150),
            'depth_cm' => $room?->depth_cm ?: max($side ?? 0, $extentY + 200),
            'given' => (bool) ($room?->width_cm && $room?->depth_cm),
        ];
    }
}
