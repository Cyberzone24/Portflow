<?php

namespace Modules\Network\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Network\Models\Connection;
use Modules\Network\Models\Device;
use Modules\Network\Models\DeviceTemplate;
use Modules\Network\Tests\NetworkFixtures;
use Tests\TestCase;

class TemplatesSuggestionsTest extends TestCase
{
    use NetworkFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildNetwork();
    }

    public function test_device_saved_as_template_and_used_for_new_device(): void
    {
        $this->switch->update(['manufacturer' => 'Huawei', 'model' => 'S5735-L8P', 'rack_units' => 1]);
        $this->port($this->switch, 'Port 1')->update(['poe' => true]);

        $this->actingAs($this->reader())->postJson("/api/v1/devices/{$this->switch->id}/template", ['name' => 'Huawei S5735-L8P'])->assertForbidden();

        $this->actingAs($this->technician());
        $template = $this->postJson("/api/v1/devices/{$this->switch->id}/template", ['name' => 'Huawei S5735-L8P'])->assertCreated()
            ->assertJsonPath('data.ports_count', 8)->assertJsonPath('data.ports.0', ['name' => 'Port 1', 'type' => 'rj45', 'poe' => true])
            ->json('data');
        $this->postJson("/api/v1/devices/{$this->switch->id}/template", ['name' => 'Huawei S5735-L8P'])->assertUnprocessable();
        $this->getJson('/api/v1/device-templates?type=switch')->assertOk()->assertJsonCount(1, 'data');

        $device = $this->postJson("/api/v1/customers/{$this->customer->id}/devices", [
            'name' => 'SW-NEU', 'type' => 'switch', 'template_id' => $template['id'], 'location_id' => $this->rack->id, 'rack_position' => 20,
        ])->assertCreated()->json('data');
        $this->assertSame(8, $device['ports_count']);
        $this->assertSame(['Huawei', 'S5735-L8P', 1], [$device['manufacturer'], $device['model'], $device['rack_units']]);
        $this->assertTrue((bool) Device::find($device['id'])->ports()->where('name', 'Port 1')->value('poe'));

        // Angaben im Formular gehen vor, Ports aus Gruppen ebenso
        $other = $this->postJson("/api/v1/customers/{$this->customer->id}/devices", [
            'name' => 'SW-ANDERS', 'type' => 'switch', 'template_id' => $template['id'], 'model' => 'S5735-L24P',
            'port_groups' => [['count' => 2, 'prefix' => 'GE0/0/', 'start' => 1]],
        ])->assertCreated()->json('data');
        $this->assertSame(['S5735-L24P', 2], [$other['model'], $other['ports_count']]);
    }

    public function test_templates_from_port_groups_can_be_edited_and_deleted(): void
    {
        $this->actingAs($this->technician());
        $id = $this->postJson('/api/v1/device-templates', [
            'name' => 'PDU 8-fach', 'type' => 'pdu', 'rack_units' => 1,
            'port_groups' => [['count' => 1, 'prefix' => 'IN ', 'type' => 'c20'], ['count' => 8, 'prefix' => 'OUT ', 'type' => 'c13']],
        ])->assertCreated()->assertJsonPath('data.ports_count', 9)->assertJsonPath('data.ports.1.name', 'OUT 1')->json('data.id');

        $this->postJson('/api/v1/device-templates', ['name' => 'Doppelt', 'type' => 'switch', 'ports' => [['name' => 'A'], ['name' => 'a']]])
            ->assertUnprocessable()->assertJsonValidationErrors('ports');
        $this->patchJson("/api/v1/device-templates/{$id}", ['name' => 'PDU 8x C13', 'ports' => [['name' => 'IN', 'type' => 'c20']]])
            ->assertOk()->assertJsonPath('data.name', 'PDU 8x C13')->assertJsonPath('data.ports_count', 1);
        $this->deleteJson("/api/v1/device-templates/{$id}")->assertNoContent();
        $this->assertSame(0, DeviceTemplate::query()->count());
    }

    public function test_default_ports_per_type(): void
    {
        $this->actingAs($this->technician());
        $this->getJson('/api/v1/network/meta')->assertJsonPath('data.default_ports.net_outlet.0.count', 2);

        $outlet = $this->postJson("/api/v1/customers/{$this->customer->id}/devices", ['name' => 'D-1.04-1', 'type' => 'net_outlet', 'default_ports' => true])
            ->assertCreated()->json('data');
        $this->assertSame(2, $outlet['ports_count']);
        $pdu = $this->postJson("/api/v1/customers/{$this->customer->id}/devices", ['name' => 'PDU-1', 'type' => 'pdu', 'default_ports' => true])->json('data');
        $this->assertSame(['c20', 'c13'], Device::find($pdu['id'])->ports()->orderBy('sort')->get()->pluck('type')->unique()->values()->all());
        // Ohne Wunsch keine Ports (API bleibt wie bisher)
        $this->postJson("/api/v1/customers/{$this->customer->id}/devices", ['name' => 'X', 'type' => 'server'])->assertJsonPath('data.ports_count', 0);
    }

    public function test_suggestions_prefer_free_ports_nearby_with_matching_media(): void
    {
        $this->actingAs($this->technician());
        $port1 = $this->port($this->switch, 'Port 1');

        // Patchpanel im selben Rack vor einem Patchpanel im Raum 1.04
        $far = Device::factory()->in($this->room)->type('patchpanel')->withPorts(['01', '02'])->create(['name' => 'PP-104']);
        // Glasfaser-Port wird nicht vorgeschlagen
        $this->port($this->patchpanel, '1.4/G.16')->update(['type' => 'lc']);
        // G.13 schon am Switch → belegt; G.14 nur zur Dose → Switch-Seite frei
        Connection::factory()->between($this->port($this->switch, 'Port 2'), $this->port($this->patchpanel, '1.4/G.13'))->create();
        $outlet = Device::factory()->in($this->room)->type('net_outlet')->withPorts(['1', '2'])->create(['name' => 'D-104']);
        Connection::factory()->between($this->port($this->patchpanel, '1.4/G.14'), $this->port($outlet, '1'))->create();

        $data = $this->getJson("/api/v1/ports/{$port1->id}/suggestions")->assertOk()->json('data');
        $this->assertSame('PP-A1', $data[0]['device']['name']);
        $this->assertSame('im selben Rack', $data[0]['near']);
        $this->assertSame(['1.4/G.14', '1.4/G.15'], array_column($data[0]['ports'], 'name'));
        $this->assertTrue($data[0]['ports'][0]['half_used']);
        $names = array_column(array_column($data, 'device'), 'name');
        $this->assertContains('PP-104', $names);
        $this->assertGreaterThan(array_search('PP-A1', $names), array_search('PP-104', $names));
        $this->assertNotContains('SW-CORE-01', $names);

        // Dose → Endgerät und Patchpanel, nicht der belegte Dosenport
        $data = $this->getJson('/api/v1/ports/'.$this->port($outlet, '2')->id.'/suggestions')->json('data');
        $this->assertSame('PP-104', $data[0]['device']['name']);
        $this->assertSame('im selben Raum', $data[0]['near']);
        $this->assertSame($far->id, $data[0]['device']['id']);
    }
}
