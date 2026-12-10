<?php

namespace Modules\Network\Services;

use Illuminate\Support\Collection;
use Modules\Network\Models\Connection;
use Modules\Network\Models\Device;
use Modules\Network\Models\DevicePort;
use Modules\Network\Models\Location;

/**
 * Vorschläge für das andere Ende einer neuen Verbindung: freie Ports mit passendem Medium in der Nähe
 * (selbes Rack, selber Raum, Etage, Gebäude), sortiert nach sinnvoller Gerätekombination und Entfernung.
 * Beispiel: Switch-Port → Patchpanel im selben Rack; Netzwerkdose → Endgerät oder Patchpanel.
 */
class ConnectionSuggestions
{
    private const NEAR = [0 => 'am selben Ort', 1 => 'eine Ebene darüber', 2 => 'zwei Ebenen darüber', 3 => 'im selben Gebäude'];

    /** Lage → Bezeichnung des gemeinsamen Orts */
    private const COMMON = [Location::RACK => 'im selben Rack', Location::ROOM => 'im selben Raum', Location::FLOOR => 'auf derselben Etage', Location::BUILDING => 'im selben Gebäude'];

    private Collection $locations;

    public function for(DevicePort $port, int $maxDevices = 8, int $perDevice = 6): array
    {
        $source = $port->device;
        $this->locations = Location::query()->where('customer_id', $source->customer_id)->get()->keyBy('id');
        $origin = $this->chain($source->location_id);
        $media = $this->media($port->type);
        $sourceClass = $this->deviceClass($source->type);

        $devices = Device::query()->where('customer_id', $source->customer_id)->whereKeyNot($source->id)->get()->keyBy('id');
        $ports = DevicePort::query()->whereIn('device_id', $devices->keys())->orderBy('sort')->get()->groupBy('device_id');
        $peers = $this->peers($source->customer_id, $devices->put($source->id, $source));

        $result = [];
        foreach ($devices as $device) {
            if ($device->is($source)) {
                continue;
            }
            $rank = $this->pairing($sourceClass, $this->deviceClass($device->type), $media);
            if ($rank === null) {
                continue;
            }
            if ($source->site_id && $device->site_id && $source->site_id !== $device->site_id) {
                continue;   // Kabel gehen nicht über Standorte
            }
            [$distance, $near] = $this->distance($origin, $this->chain($device->location_id));
            $free = collect($ports[$device->id] ?? [])
                ->filter(fn (DevicePort $p) => $p->status !== 'deactivated' && $this->compatible($media, $this->media($p->type))
                    && $this->isFree($p, $device, $sourceClass, $peers[$p->id] ?? []))
                ->take($perDevice);
            if ($free->isEmpty()) {
                continue;
            }
            $result[] = [
                'device' => ['id' => $device->id, 'name' => $device->name, 'type' => $device->type, 'location' => $device->location_id ? $this->path($device->location_id) : null],
                'rank' => $rank,
                'distance' => $distance,
                'near' => $near,
                'ports' => $free->map(fn (DevicePort $p) => ['id' => $p->id, 'name' => $p->name, 'type' => $p->type, 'half_used' => isset($peers[$p->id])])->values()->all(),
            ];
        }

        usort($result, fn ($a, $b) => [$a['distance'], $a['rank'], $a['device']['name']] <=> [$b['distance'], $b['rank'], $b['device']['name']]);

        return array_slice($result, 0, $maxDevices);
    }

    /** Port-ID → Klassen der Geräte am anderen Ende (Ist oder Soll) */
    private function peers(string $customerId, Collection $devices): array
    {
        $deviceOfPort = DevicePort::query()->whereIn('device_id', $devices->keys())->pluck('device_id', 'id');
        $peers = [];
        foreach (Connection::query()->where('customer_id', $customerId)->get() as $c) {
            foreach ([[$c->port_a_id, $c->port_b_id], [$c->expected_port_a_id, $c->expected_port_b_id]] as [$a, $b]) {
                foreach ([[$a, $b], [$b, $a]] as [$self, $other]) {
                    if (! $self) {
                        continue;
                    }
                    $class = $other && isset($deviceOfPort[$other]) ? $this->deviceClass($devices[$deviceOfPort[$other]]->type) : 'open';
                    $peers[$self][$c->id] = $class;
                }
            }
        }

        return $peers;
    }

    /**
     * Frei: kein Kabel. Durchreichen (Patchpanel, Dose, Kupplung) haben zwei Seiten: frei, solange die Seite
     * zur Quelle hin noch offen ist (Switch → Patchpanel, das nur zur Dose verbunden ist).
     */
    private function isFree(DevicePort $port, Device $device, string $sourceClass, array $peers): bool
    {
        if (! $peers) {
            return true;
        }
        if (! $device->isPassthrough() || count($peers) > 1) {
            return false;
        }
        $existing = reset($peers);

        return $this->side($existing) !== $this->side($sourceClass);
    }

    /** Infrastrukturseite (Switch, Patchpanel zum Switch) oder Feldseite (Dose, Endgerät) */
    private function side(string $class): string
    {
        return in_array($class, ['infra', 'power'], true) ? 'infra' : ($class === 'patchpanel' ? 'panel' : 'field');
    }

    /** Klassen: infra, patchpanel, outlet, coupler, power, endpoint */
    private function deviceClass(string $type): string
    {
        return match (true) {
            in_array($type, config('network.infrastructure_types', []), true) => 'infra',
            $type === 'patchpanel' => 'patchpanel',
            $type === 'net_outlet' => 'outlet',
            $type === 'coupler' => 'coupler',
            in_array($type, ['pdu', 'ups'], true) => 'power',
            default => 'endpoint',
        };
    }

    /** Wie sinnvoll ist die Kombination? 0 = typisch, 2 = möglich, null = nicht vorschlagen */
    private function pairing(string $from, string $to, string $media): ?int
    {
        if ($media === 'power') {
            return $to === 'power' ? 0 : 1;
        }
        $table = [
            'infra' => ['patchpanel' => 0, 'infra' => 1, 'coupler' => 1, 'outlet' => 2, 'endpoint' => 2],
            'patchpanel' => ['infra' => 0, 'outlet' => 0, 'patchpanel' => 1, 'coupler' => 1, 'endpoint' => 2],
            'outlet' => ['endpoint' => 0, 'patchpanel' => 0, 'infra' => 1, 'coupler' => 1],
            'coupler' => ['patchpanel' => 0, 'outlet' => 0, 'infra' => 1, 'endpoint' => 1, 'coupler' => 2],
            'endpoint' => ['outlet' => 0, 'infra' => 1, 'patchpanel' => 1, 'coupler' => 1],
            'power' => ['endpoint' => 1, 'infra' => 1],
        ];

        return $table[$from][$to] ?? null;
    }

    private function media(?string $type): string
    {
        foreach (config('network.port_media', []) as $media => $types) {
            if (in_array($type, $types, true)) {
                return $media;
            }
        }

        return 'other';
    }

    private function compatible(string $a, string $b): bool
    {
        return $a === $b || ($a === 'other' && $b !== 'power') || ($b === 'other' && $a !== 'power');
    }

    /** Ort und alle Eltern, vom Ort nach oben */
    private function chain(?string $locationId): array
    {
        $chain = [];
        for ($id = $locationId, $guard = 0; $id && isset($this->locations[$id]) && $guard < 32; $id = $this->locations[$id]->parent_id, $guard++) {
            $chain[] = $id;
        }

        return $chain;
    }

    /** @return array{int, string} Entfernung in Ebenen bis zum gemeinsamen Ort und Bezeichnung */
    private function distance(array $origin, array $other): array
    {
        if (! $origin || ! $other) {
            return [9, __('ohne Ort')];
        }
        foreach ($origin as $level => $id) {
            if (in_array($id, $other, true)) {
                $type = $this->locations[$id]->type;

                return [$level, __(self::COMMON[$type] ?? self::NEAR[min($level, 3)])];
            }
        }

        return [8, 'am Standort'];
    }

    private function path(string $locationId): string
    {
        return implode(' / ', array_reverse(array_map(fn ($id) => $this->locations[$id]->name, $this->chain($locationId))));
    }
}
