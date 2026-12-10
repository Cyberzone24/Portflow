<?php

namespace Modules\Network\Services\Exchange;

use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Modules\Customers\Models\Customer;
use Modules\Customers\Models\Site;
use Modules\Network\Models\Connection;
use Modules\Network\Models\Device;
use Modules\Network\Models\DevicePort;
use Modules\Network\Models\IpRange;
use Modules\Network\Models\Location;
use Modules\Network\Models\Vlan;
use Modules\Network\Models\Wlan;
use Modules\Network\Services\CustomFields;

/** Netzwerkdoku eines Kunden als Zeilen je Bereich (für CSV und JSON) */
class Exporter
{
    private array $sites = [];

    private array $paths = [];

    public function __construct(private Customer $customer) {}

    /** Gesamtes Dokument für JSON */
    public function document(): array
    {
        $doc = [
            'format' => Schema::FORMAT,
            'version' => Schema::VERSION,
            'exported_at' => now()->toIso8601String(),
            'customer' => ['customer_number' => $this->customer->customer_number, 'name' => $this->customer->name],
        ];
        foreach (array_keys(Schema::ENTITIES) as $entity) {
            $doc[$entity] = $this->rows($entity);
        }

        return $doc;
    }

    /** @return list<array<string, mixed>> */
    public function rows(string $entity): array
    {
        $this->prepare();
        $rows = $this->baseRows($entity);
        $kind = Schema::CUSTOM_ENTITIES[$entity] ?? null;
        if (! $kind) {
            return $rows;
        }
        // Eigene Felder als zusätzliche Spalten (#59); Werte kommen aus der Spalte „custom“ des Objekts
        $fields = CustomFields::definitions($kind, $this->customer->id);
        if ($fields->isEmpty()) {
            return array_map(fn ($r) => Arr::except($r, ['_custom']), $rows);
        }

        return array_map(function ($row) use ($fields) {
            $values = $row['_custom'] ?? [];
            unset($row['_custom']);
            foreach ($fields as $f) {
                $v = $values[$f->key] ?? null;
                $row[Schema::CUSTOM_PREFIX.$f->key] = is_bool($v) ? ($v ? 'ja' : 'nein') : $v;
            }

            return $row;
        }, $rows);
    }

    private function baseRows(string $entity): array
    {
        return match ($entity) {
            'locations' => $this->locations(),
            'vlans' => Vlan::query()->where('customer_id', $this->customer->id)->orderBy('vid')->get()
                ->map(fn (Vlan $v) => ['id' => $v->id, 'site' => $this->sites[$v->site_id] ?? null] + $v->only(['vid', 'name', 'description', 'color']))->all(),
            'ip_ranges' => IpRange::query()->where('customer_id', $this->customer->id)->with('vlan')->orderBy('cidr')->get()
                ->map(fn (IpRange $r) => ['id' => $r->id, 'site' => $this->sites[$r->site_id] ?? null, 'vlan' => $r->vlan?->vid]
                    + $r->only(['name', 'cidr', 'gateway', 'dns_servers', 'dns_zone', 'dhcp_server', 'dhcp_start', 'dhcp_end']))->all(),
            'wlans' => Wlan::query()->where('customer_id', $this->customer->id)->with('vlan')->orderBy('ssid')->get()
                ->map(fn (Wlan $w) => ['id' => $w->id, 'site' => $this->sites[$w->site_id] ?? null, 'vlan' => $w->vlan?->vid]
                    + $w->only(['ssid', 'security', 'protocol', 'encryption', 'is_guest', 'client_isolation', 'hidden', 'enabled', 'description']))->all(),
            'devices' => $this->devices()->map(fn (Device $d) => [
                'id' => $d->id,
                'site' => $this->sites[$d->site_id] ?? null,
                'location' => $this->paths[$d->location_id] ?? null,
            ] + $d->only(['name', 'type', 'status', 'manufacturer', 'model', 'serial', 'asset_tag', 'mac_address', 'mgmt_ip', 'firmware',
                'rack_position', 'rack_units', 'weight_kg', 'power_w', 'phase', 'stack_group', 'stack_unit', 'description']) + ['_custom' => $d->custom])->all(),
            'ports' => $this->ports(),
            'connections' => $this->connections(),
        };
    }

    private function prepare(): void
    {
        if ($this->sites) {
            return;
        }
        $this->sites = Site::query()->where('customer_id', $this->customer->id)->pluck('name', 'id')->all();
        $locations = Location::query()->where('customer_id', $this->customer->id)->get()->keyBy('id');
        foreach ($locations as $location) {
            $names = [];
            for ($l = $location, $guard = 0; $l && $guard < 32; $l = $locations[$l->parent_id] ?? null, $guard++) {
                array_unshift($names, $l->name);
            }
            $this->paths[$location->id] = implode(' / ', $names);
        }
    }

    private function locations(): array
    {
        return Location::query()->where('customer_id', $this->customer->id)->get()
            ->map(fn (Location $l) => [
                'id' => $l->id, 'site' => $this->sites[$l->site_id] ?? null, 'path' => $this->paths[$l->id],
            ] + $l->only(['type', 'status', 'rack_units', 'max_load_kg', 'floor_area_m2', 'width_cm', 'depth_cm', 'pos_x_cm', 'pos_y_cm', 'rotation', 'description']) + ['_custom' => $l->custom])
            // Eltern vor Kindern, damit die Datei direkt wieder importierbar ist
            ->sortBy(fn ($row) => [substr_count($row['path'], ' / '), $row['site'], $row['path']])->values()->all();
    }

    private function devices(): Collection
    {
        return Device::query()->where('customer_id', $this->customer->id)->orderBy('name')->get();
    }

    private function ports(): array
    {
        $names = $this->devices()->pluck('name', 'id');

        return DevicePort::query()->whereIn('device_id', $names->keys())->with(['vlans' => fn ($q) => $q->where('is_expected', true)->orderBy('vlan')])
            ->orderBy('device_id')->orderBy('sort')->get()
            ->sortBy(fn (DevicePort $p) => [$names[$p->device_id], $p->sort])
            ->map(fn (DevicePort $p) => [
                'id' => $p->id, 'device' => $names[$p->device_id],
            ] + $p->only(['name', 'sort', 'type', 'status', 'poe', 'coupling', 'description']) + [
                'expected_vlans' => VlanList::format($p->vlans),
            ] + $p->only(['expected_speed', 'expected_ip', 'expected_hostname', 'expected_dhcp']) + ['_custom' => $p->custom])->values()->all();
    }

    private function connections(): array
    {
        $ports = DevicePort::query()->whereHas('device', fn ($q) => $q->where('customer_id', $this->customer->id))
            ->with('device:id,name')->get(['id', 'device_id', 'name'])->keyBy('id');
        $end = fn (?string $id) => $id && isset($ports[$id]) ? [$ports[$id]->device->name, $ports[$id]->name] : [null, null];

        return Connection::query()->where('customer_id', $this->customer->id)->orderBy('created_at')->get()
            ->map(function (Connection $c) use ($end) {
                [$ad, $ap] = $end($c->port_a_id);
                [$bd, $bp] = $end($c->port_b_id);
                [$ead, $eap] = $end($c->expected_port_a_id);
                [$ebd, $ebp] = $end($c->expected_port_b_id);

                return [
                    'id' => $c->id, 'a_device' => $ad, 'a_port' => $ap, 'b_device' => $bd, 'b_port' => $bp,
                    'expected_a_device' => $ead, 'expected_a_port' => $eap, 'expected_b_device' => $ebd, 'expected_b_port' => $ebp,
                ] + $c->only(['cable_name', 'cable_type', 'length_m', 'crossover', 'speed', 'group', 'status', 'description']) + ['_custom' => $c->custom];
            })->all();
    }
}
