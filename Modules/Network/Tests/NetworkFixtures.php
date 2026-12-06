<?php

namespace Modules\Network\Tests;

use Modules\Customers\Models\Customer;
use Modules\Customers\Models\Site;
use Modules\Network\Models\Device;
use Modules\Network\Models\DevicePort;
use Modules\Network\Models\Location;

/**
 * Testnetz wie im DEV-Testprotokoll: Haus A → 1. OG → Raum 1.04 und Serverraum mit Rack,
 * Patchpanel „PP-A1“ (Ports 1.4/G.13–16), Switch „SW-CORE-01“ (Port 1–8, Chassis-MAC).
 */
trait NetworkFixtures
{
    protected Customer $customer;

    protected Site $site;

    protected Location $building;

    protected Location $room;

    protected Location $rack;

    protected Device $patchpanel;

    protected Device $switch;

    protected function buildNetwork(?Customer $customer = null): void
    {
        $this->customer = $customer ?? Customer::factory()->create();
        $this->site = Site::factory()->create(['customer_id' => $this->customer->id, 'name' => 'Zentrale']);
        $this->building = $this->location('building', 'Haus A');
        $floor = $this->location('floor', '1. OG', $this->building);
        $this->room = $this->location('room', '1.04', $floor);
        $serverRoom = $this->location('room', 'Serverraum', $floor);
        $this->rack = $this->location('rack', 'Rack 1', $serverRoom, ['rack_units' => 42]);

        $this->patchpanel = Device::factory()->in($this->rack)->type('patchpanel')
            ->withPorts(['1.4/G.13', '1.4/G.14', '1.4/G.15', '1.4/G.16'])->create(['name' => 'PP-A1']);
        $this->switch = Device::factory()->in($this->rack)->type('switch')
            ->withPorts(array_map(fn ($i) => "Port {$i}", range(1, 8)))
            ->create(['name' => 'SW-CORE-01', 'mac_address' => 'AA:BB:CC:00:00:01']);
    }

    protected function location(string $type, string $name, ?Location $parent = null, array $extra = []): Location
    {
        return Location::create($extra + [
            'customer_id' => $this->customer->id, 'site_id' => $parent?->site_id ?? $this->site->id,
            'parent_id' => $parent?->id, 'type' => $type, 'name' => $name,
        ]);
    }

    protected function port(Device $device, string $name): DevicePort
    {
        return $device->ports()->where('name', $name)->firstOrFail();
    }

    protected function lldp(string $port = 'Port 2'): array
    {
        return ['chassis_id' => 'aa-bb-cc-00-00-01', 'sys_name' => 'SW-CORE-01', 'port_id' => $port];
    }
}
