<?php

namespace Modules\Network\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Modules\Customers\Models\Customer;
use Modules\Network\Models\Connection;
use Modules\Network\Models\Device;
use Modules\Network\Tests\NetworkFixtures;
use Tests\TestCase;

class NetworkCrudTest extends TestCase
{
    use NetworkFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildNetwork();
    }

    public function test_location_hierarchy_is_validated(): void
    {
        $this->actingAs($this->technician());
        $url = "/api/v1/customers/{$this->customer->id}/locations";

        $this->postJson($url, ['site_id' => $this->site->id, 'type' => 'floor', 'name' => 'EG'])->assertUnprocessable()->assertJsonValidationErrors('parent_id');
        $this->postJson($url, ['site_id' => $this->site->id, 'type' => 'building', 'name' => 'Haus A'])->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->postJson($url, ['site_id' => $this->site->id, 'type' => 'rack', 'name' => 'Rack 9', 'parent_id' => $this->room->id, 'rack_units' => 24])
            ->assertCreated()->assertJsonPath('data.path', 'Haus A / 1. OG / 1.04 / Rack 9');
        $this->patchJson("/api/v1/locations/{$this->building->id}", ['parent_id' => $this->room->id])->assertUnprocessable();

        $list = $this->getJson($url)->assertOk()->json('data');
        $this->assertSame('Haus A', $list[0]['path']);
        $this->deleteJson("/api/v1/locations/{$this->building->id}")->assertStatus(409);
    }

    public function test_patchpanel_with_ports_is_created_in_one_step(): void
    {
        $this->actingAs($this->technician());
        $response = $this->postJson("/api/v1/customers/{$this->customer->id}/devices", [
            'name' => 'PP-A2', 'type' => 'patchpanel', 'location_id' => $this->rack->id, 'rack_position' => 10, 'rack_units' => 1,
            'port_groups' => [['count' => 24, 'prefix' => '1.4/H.', 'pad' => 2]],
        ])->assertCreated();

        $response->assertJsonPath('data.ports_count', 24)->assertJsonPath('data.ports.0.name', '1.4/H.01')
            ->assertJsonPath('data.site_id', $this->site->id)->assertJsonPath('data.location.path', 'Haus A / 1. OG / Serverraum / Rack 1');
    }

    public function test_device_detail_lists_links_neighbors_and_clients_per_port(): void
    {
        $this->actingAs($this->technician());
        $p1 = $this->port($this->switch, 'Port 1');
        $pp = $this->port($this->patchpanel, '1.4/G.15');
        Connection::factory()->between($p1, $pp)->create(['expected_port_a_id' => $p1->id, 'expected_port_b_id' => $pp->id]);
        $p1->neighbors()->create(['remote_sys_name' => 'UDM', 'remote_chassis_id' => 'AA:BB:CC:00:00:10', 'remote_port_id' => 'Port 5', 'source' => 'unifi', 'first_seen_at' => now(), 'last_seen_at' => now()]);
        $p1->nodes()->create(['mac_address' => 'DE:AD:BE:EF:00:01', 'first_seen_at' => now(), 'last_seen_at' => now()]);

        $port = collect($this->getJson("/api/v1/devices/{$this->switch->id}")->assertOk()->json('data.ports'))->firstWhere('name', 'Port 1');

        $this->assertSame(['PP-A1', '1.4/G.15', true, true], [$port['links'][0]['peer']['device_name'], $port['links'][0]['peer']['port_name'], $port['links'][0]['actual'], $port['links'][0]['expected']]);
        $this->assertSame('UDM', $port['neighbors'][0]['sys_name']);
        $this->assertSame('DE:AD:BE:EF:00:01', $port['nodes'][0]['mac_address']);
    }

    public function test_rack_units_are_checked(): void
    {
        $this->actingAs($this->technician());
        $url = "/api/v1/customers/{$this->customer->id}/devices";
        $this->postJson($url, ['name' => 'Server 1', 'type' => 'server', 'location_id' => $this->rack->id, 'rack_position' => 20, 'rack_units' => 2])->assertCreated();

        $this->postJson($url, ['name' => 'Server 2', 'type' => 'server', 'location_id' => $this->rack->id, 'rack_position' => 21])
            ->assertUnprocessable()->assertJsonPath('errors.rack_position.0', 'HE belegt durch „Server 1“ (HE 20).');
        $this->postJson($url, ['name' => 'Server 3', 'type' => 'server', 'location_id' => $this->rack->id, 'rack_position' => 42, 'rack_units' => 2])
            ->assertUnprocessable();
        $this->postJson($url, ['name' => 'Server 4', 'type' => 'server', 'location_id' => $this->rack->id, 'rack_position' => 22])->assertCreated();
    }

    public function test_port_update_sets_expected_values_but_not_observed_ones(): void
    {
        $this->actingAs($this->technician());
        $port = $this->port($this->switch, 'Port 3');

        $this->patchJson("/api/v1/ports/{$port->id}", [
            'expected_speed' => 1000, 'speed' => 10, 'mac_address' => 'AA:AA:AA:AA:AA:AA',
            'expected_vlans' => [['vlan' => 10, 'tagged' => false], ['vlan' => 20, 'tagged' => true]],
        ])->assertOk()->assertJsonPath('data.expected.speed', 1000)->assertJsonPath('data.expected.vlans.1.vlan', 20);

        $port->refresh();
        $this->assertNull($port->speed, 'Ist-Werte schreibt nur der Abgleich');
        $this->assertNull($port->mac_address);
        $this->patchJson("/api/v1/ports/{$port->id}", ['expected_vlans' => [['vlan' => 10, 'tagged' => false], ['vlan' => 11, 'tagged' => false]]])->assertUnprocessable();
        $this->patchJson("/api/v1/ports/{$port->id}", ['name' => 'port 01'])->assertUnprocessable();
    }

    public function test_connections_respect_port_capacity(): void
    {
        $this->actingAs($this->technician());
        $url = "/api/v1/customers/{$this->customer->id}/connections";
        $p1 = $this->port($this->switch, 'Port 1');
        $p2 = $this->port($this->switch, 'Port 2');
        $pp = $this->port($this->patchpanel, '1.4/G.15');
        $outlet = Device::factory()->in($this->room)->type('net_outlet')->withPorts(['1.4/G.15'])->create(['name' => 'Dose']);

        $this->postJson($url, ['port_a_id' => $p1->id, 'port_b_id' => $pp->id])->assertCreated();
        // Durchreiche: zweites Bein zur Dose ist erlaubt
        $this->postJson($url, ['port_a_id' => $pp->id, 'port_b_id' => $outlet->ports()->first()->id])->assertCreated();
        // Zweiter Switch an dasselbe Bein: Konflikt, mit replace ersetzt
        $this->postJson($url, ['port_a_id' => $p2->id, 'port_b_id' => $pp->id])->assertStatus(409)->assertJsonCount(1, 'conflicts');
        $this->postJson($url, ['port_a_id' => $p2->id, 'port_b_id' => $pp->id, 'replace' => true])->assertCreated();
        $this->assertSame(2, Connection::count());
        $this->assertFalse(Connection::where('port_a_id', $p1->id)->exists());

        $this->postJson($url, ['port_a_id' => $p1->id])->assertUnprocessable();
        $this->postJson($url, ['port_a_id' => $p1->id, 'port_b_id' => $p1->id])->assertUnprocessable();
    }

    public function test_deleting_a_device_removes_its_cables(): void
    {
        $this->actingAs($this->technician());
        Connection::factory()->between($this->port($this->switch, 'Port 1'), $this->port($this->patchpanel, '1.4/G.15'))->create();

        $this->deleteJson("/api/v1/devices/{$this->switch->id}")->assertNoContent();
        $this->assertSame(0, Connection::count(), 'Keine leeren Verbindungen (#16)');
    }

    public function test_vlans_and_ip_ranges(): void
    {
        $this->actingAs($this->technician());
        $vlan = $this->postJson("/api/v1/customers/{$this->customer->id}/vlans", ['vid' => 10, 'name' => 'Office', 'color' => '#3366ff'])->assertCreated()->json('data');
        $this->postJson("/api/v1/customers/{$this->customer->id}/vlans", ['vid' => 10, 'name' => 'Doppelt'])->assertUnprocessable();
        $this->postJson("/api/v1/customers/{$this->customer->id}/vlans", ['vid' => 4095, 'name' => 'Ungültig'])->assertUnprocessable();

        $this->postJson("/api/v1/customers/{$this->customer->id}/ip-ranges", ['cidr' => '10.0.10.0/24', 'vlan_id' => $vlan['id'], 'gateway' => '10.0.10.1'])
            ->assertCreated()->assertJsonPath('data.vlan.vid', 10);
        $this->postJson("/api/v1/customers/{$this->customer->id}/ip-ranges", ['cidr' => '10.0.10.0/33'])->assertUnprocessable();
        $this->getJson("/api/v1/customers/{$this->customer->id}/vlans")->assertJsonPath('data.0.ip_ranges.0.cidr', '10.0.10.0/24');
    }

    public function test_customer_scoping_and_permissions(): void
    {
        $foreign = Customer::factory()->create();
        $scoped = $this->reader();
        $scoped->customers()->attach($this->customer);

        $this->actingAs($scoped)->getJson("/api/v1/customers/{$this->customer->id}/devices")->assertOk()->assertJsonCount(2, 'data');
        $this->getJson("/api/v1/devices/{$this->switch->id}")->assertOk();
        $this->getJson("/api/v1/customers/{$foreign->id}/devices")->assertForbidden();
        $this->patchJson("/api/v1/devices/{$this->switch->id}", ['name' => 'x'])->assertForbidden();
        $this->postJson("/api/v1/customers/{$this->customer->id}/devices", ['name' => 'x', 'type' => 'switch'])->assertForbidden();

        $foreignDevice = Device::factory()->create(['customer_id' => $foreign->id]);
        $this->getJson("/api/v1/devices/{$foreignDevice->id}")->assertForbidden();

        $this->customer->update(['archived_at' => now()]);
        $this->actingAs($this->technician())->patchJson("/api/v1/devices/{$this->switch->id}", ['name' => 'x'])->assertForbidden();
    }

    public function test_read_token_cannot_write(): void
    {
        Sanctum::actingAs($this->technician(), ['read']);
        $this->getJson("/api/v1/customers/{$this->customer->id}/portview")->assertOk();
        $this->postJson("/api/v1/customers/{$this->customer->id}/links", ['recorded_port' => '1.4/G.15', 'room' => '1.04'])->assertForbidden();
    }

    public function test_search_finds_devices_ports_and_clients_in_visible_customers_only(): void
    {
        $port = $this->port($this->switch, 'Port 4');
        $port->nodes()->create(['mac_address' => 'DE:AD:BE:EF:00:01', 'ip' => '10.0.0.50', 'hostname' => 'drucker-eg', 'first_seen_at' => now(), 'last_seen_at' => now()]);
        $foreign = Customer::factory()->create();
        Device::factory()->create(['customer_id' => $foreign->id, 'name' => 'SW-CORE-02']);

        $scoped = $this->reader();
        $scoped->customers()->attach($this->customer);
        $this->actingAs($scoped);

        $kinds = fn (string $q) => collect($this->getJson('/api/v1/search?q='.urlencode($q))->assertOk()->json('data'));
        $this->assertSame(['SW-CORE-01'], $kinds('sw-core')->where('kind', 'device')->pluck('title')->all());
        $this->assertSame('drucker-eg', $kinds('deadbeef0001')->firstWhere('kind', 'client')['title']);
        $this->assertSame('drucker-eg', $kinds('de:ad:be:ef')->firstWhere('kind', 'client')['title']);
        $this->assertStringContainsString('SW-CORE-01 · Port 4', $kinds('drucker')->firstWhere('kind', 'client')['subtitle']);
        $this->assertTrue($kinds('Serverraum')->contains('kind', 'location'));
    }

    public function test_journal_lists_recorded_events(): void
    {
        $this->actingAs($this->technician());
        $this->postJson("/api/v1/customers/{$this->customer->id}/links", ['room' => '1.04', 'recorded_port' => '1.4/G.15'])->assertCreated();

        $this->getJson("/api/v1/customers/{$this->customer->id}/journal")->assertOk()
            ->assertJsonPath('data.0.action', 'link_recorded')
            ->assertJsonPath('data.0.subject_type', 'Connection');
        $this->getJson('/api/v1/network/meta')->assertOk()->assertJsonPath('data.location_types.room', 'Raum');
    }
}
