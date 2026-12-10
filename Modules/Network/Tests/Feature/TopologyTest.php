<?php

namespace Modules\Network\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Customers\Models\Customer;
use Modules\Customers\Models\Site;
use Modules\Network\Models\Connection;
use Modules\Network\Models\Device;
use Modules\Network\Models\DevicePort;
use Modules\Network\Models\DevicePortNeighbor;
use Modules\Network\Services\Topology;
use Modules\Network\Tests\NetworkFixtures;
use Tests\TestCase;

class TopologyTest extends TestCase
{
    use NetworkFixtures, RefreshDatabase;

    private Device $router;

    private Device $accessA;

    private Device $accessB;

    private Device $ap;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildNetwork(Customer::factory()->create());
        $this->router = Device::factory()->in($this->rack)->type('router')->withPorts(['WAN', 'LAN1'])->create(['name' => 'RT-01']);
        // Absichtlich alphabetisch umgekehrt: Reihenfolge folgt den Ports am Core, nicht dem Namen
        $this->accessA = Device::factory()->in($this->room)->type('switch')->withPorts(['GE1', 'GE2', 'GE24'])->create(['name' => 'SW-A', 'mac_address' => 'AA:BB:CC:00:00:0A']);
        $this->accessB = Device::factory()->in($this->room)->type('switch')->withPorts(['GE1', 'GE24'])->create(['name' => 'SW-B', 'mac_address' => 'AA:BB:CC:00:00:0B']);
        $this->ap = Device::factory()->in($this->room)->type('access_point')->withPorts(['eth0'])->create(['name' => 'AP-01', 'mgmt_ip' => '10.0.0.50']);
        $pc = Device::factory()->in($this->room)->type('desktop')->withPorts(['eth0'])->create(['name' => 'PC-01']);
        $outlet = Device::factory()->in($this->room)->type('net_outlet')->withPorts(['A'])->create(['name' => 'D-1.04-1']);

        $this->connect($this->port($this->router, 'LAN1'), $this->port($this->switch, 'Port 1'));
        // Core Port 2 → SW-B, Port 3 → SW-A (über das Patchfeld, LWL)
        $this->connect($this->port($this->switch, 'Port 2'), $this->port($this->accessB, 'GE24'));
        $this->connect($this->port($this->switch, 'Port 3'), $this->port($this->patchpanel, '1.4/G.13'), 'OM4');
        $this->connect($this->port($this->patchpanel, '1.4/G.13'), $this->port($this->accessA, 'GE24'), 'OM4');
        $this->connect($this->port($this->accessA, 'GE1'), $this->port($this->ap, 'eth0'));
        $this->connect($this->port($this->accessA, 'GE2'), $this->port($outlet, 'A'));
        $this->connect($this->port($outlet, 'A'), $this->port($pc, 'eth0'));

        // LLDP: SW-B meldet den Core korrekt, SW-A meldet einen anderen Core-Port als dokumentiert, Core sieht ein unbekanntes Gerät
        $this->neighbor($this->port($this->accessB, 'GE24'), 'SW-CORE-01', 'AA:BB:CC:00:00:01', 'Port 2');
        $this->neighbor($this->port($this->accessA, 'GE24'), 'SW-CORE-01', 'AA:BB:CC:00:00:01', 'Port 5');
        $this->neighbor($this->port($this->switch, 'Port 8'), 'fremd-sw.lan', '11:22:33:44:55:66', 'gi0/1');
        $this->port($this->accessA, 'GE24')->update(['type' => 'sfp', 'speed' => 10000]);
        $this->port($this->accessA, 'GE1')->vlans()->createMany([['vlan' => 10, 'tagged' => false, 'is_expected' => true], ['vlan' => 20, 'tagged' => true, 'is_expected' => true]]);
    }

    private function connect(DevicePort $a, DevicePort $b, ?string $cable = null): void
    {
        Connection::factory()->between($a, $b)->create(['cable_type' => $cable]);
    }

    private function neighbor(DevicePort $port, string $name, string $chassis, string $remotePort): void
    {
        DevicePortNeighbor::create(['device_port_id' => $port->id, 'remote_sys_name' => $name, 'remote_chassis_id' => $chassis,
            'remote_port_id' => $remotePort, 'source' => 'snmp', 'first_seen_at' => now(), 'last_seen_at' => now()]);
    }

    public function test_grid_layout_is_tiered_and_follows_uplink_ports(): void
    {
        $t = $this->actingAs($this->technician())->getJson("/api/v1/customers/{$this->customer->id}/topology")->assertOk()->json('data');
        $nodes = collect($t['nodes'])->keyBy('name');

        // Ebenen: Router → Core → Access → AP; keine Durchreichen und Endgeräte als Knoten
        $this->assertSame(0, $nodes['RT-01']['grid']['y']);
        $this->assertSame(1, $nodes['SW-CORE-01']['grid']['y']);
        $this->assertSame(2, $nodes['SW-A']['grid']['y']);
        $this->assertSame(2, $nodes['SW-B']['grid']['y']);
        $this->assertSame(3, $nodes['AP-01']['grid']['y']);
        $this->assertFalse($nodes->has('PP-A1'));
        $this->assertFalse($nodes->has('PC-01'));
        $this->assertSame(1, $nodes['SW-A']['endpoints']);

        // Reihenfolge nach Uplink-Port am Core (Port 2 = SW-B vor Port 3 = SW-A), Eltern mittig auf ganzzahligem Raster
        $this->assertLessThan($nodes['SW-A']['grid']['x'], $nodes['SW-B']['grid']['x']);
        $this->assertSame($nodes['SW-A']['grid']['x'], $nodes['AP-01']['grid']['x']);
        foreach ($t['nodes'] as $n) {
            $this->assertIsInt($n['grid']['x']);
        }
        $positions = collect($t['nodes'])->map(fn ($n) => "{$n['grid']['x']},{$n['grid']['y']}");
        $this->assertSame($positions->count(), $positions->unique()->count());
        $this->assertSame(['Router', 'Core', 'Access', 'Access Points'], array_column($t['rows'], 'label'));

        // Deterministisch: gleiche Daten, gleiches Bild
        $again = app(Topology::class)->build($this->customer->id);
        $this->assertSame(collect($t['nodes'])->pluck('grid', 'id')->all(), collect($again['nodes'])->pluck('grid', 'id')->all());
    }

    public function test_links_carry_state_path_medium_and_vlans(): void
    {
        $t = app(Topology::class)->build($this->customer->id, null, false, true);
        $nodes = collect($t['nodes'])->keyBy('id');
        $between = fn (Device $x, $y) => collect($t['links'])->filter(fn ($l) => [$l['a']['device_id'], $l['b']['device_id']] == [$x->id, $y] || [$l['b']['device_id'], $l['a']['device_id']] == [$x->id, $y])->values();

        $this->assertSame('ok', $between($this->accessB, $this->switch->id)->sole()['state']);
        $coreA = $between($this->accessA, $this->switch->id);
        $this->assertEqualsCanonicalizing(['mismatch', 'observed'], $coreA->pluck('state')->all());
        $documented = $coreA->firstWhere('state', 'mismatch');
        $this->assertSame(['PP-A1 1.4/G.13'], $documented['path']);
        $this->assertSame(['OM4'], $documented['cable_types']);
        $this->assertSame('fiber', $documented['medium']);

        $ap = $between($this->ap, $this->accessA->id)->sole();
        $this->assertSame('documented', $ap['state']);
        $side = $ap['a']['device_id'] === $this->accessA->id ? $ap['a'] : $ap['b'];
        $this->assertSame(['untagged' => [10], 'tagged' => [20], 'source' => 'expected'], $side['port']['vlans']);

        // Unbekannter LLDP-Nachbar als eigener Knoten
        $ghost = $nodes->firstWhere('kind', 'unknown');
        $this->assertSame('fremd-sw.lan', $ghost['name']);
        $this->assertSame('observed', $between($this->switch, $ghost['id'])->sole()['state']);
        $this->assertSame(2, $t['counts']['states']['observed']);
    }

    public function test_endpoints_site_filter_and_location_grid(): void
    {
        $t = app(Topology::class)->build($this->customer->id, null, true);
        $pc = collect($t['nodes'])->firstWhere('name', 'PC-01');
        $this->assertSame('endpoint', $pc['kind']);
        $swA = collect($t['nodes'])->firstWhere('name', 'SW-A');
        $this->assertSame($swA['grid']['y'] + 1, $pc['grid']['y']);

        // Standort-Raster: Räume in Netzreihenfolge (Serverraum mit dem Core zuerst), Racks zählen zum Raum
        $this->assertSame(['Haus A / 1. OG / Serverraum', 'Haus A / 1. OG / 1.04'], array_column($t['groups'], 'label'));
        $core = collect($t['nodes'])->firstWhere('name', 'SW-CORE-01');
        $this->assertSame($core['grid']['y'], $core['location_grid']['y']);

        // Gerät an anderem Standort: nur Kanten mit einem Ende am Standort, Gegenstelle als „außerhalb“
        $other = Site::factory()->create(['customer_id' => $this->customer->id, 'name' => 'Lager']);
        $this->accessB->update(['site_id' => $other->id]);
        $t = $this->actingAs($this->technician())->getJson("/api/v1/customers/{$this->customer->id}/topology?site_id={$other->id}")->assertOk()->json('data');
        $this->assertEqualsCanonicalizing(['SW-B', 'SW-CORE-01'], array_column($t['nodes'], 'name'));
        $this->assertTrue(collect($t['nodes'])->firstWhere('name', 'SW-CORE-01')['outside_site']);

        $this->actingAs($this->reader())->getJson("/api/v1/customers/{$this->customer->id}/topology")->assertForbidden();
    }
}
