<?php

namespace Modules\Network\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Network\Models\Connection;
use Modules\Network\Models\Device;
use Modules\Network\Models\Location;
use Modules\Network\Tests\NetworkFixtures;
use Tests\TestCase;

class Scene3DTest extends TestCase
{
    use NetworkFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildNetwork();
    }

    private function powerPort(Device $d, string $name, string $type): string
    {
        return $d->ports()->create(['name' => $name, 'type' => $type])->id;
    }

    private function cable(string $a, string $b): void
    {
        Connection::create(['customer_id' => $this->customer->id, 'port_a_id' => $a, 'port_b_id' => $b, 'expected_port_a_id' => $a, 'expected_port_b_id' => $b]);
    }

    public function test_room_scene_with_layout_cables_and_power_per_phase(): void
    {
        $serverRoom = $this->rack->parent;
        $serverRoom->update(['width_cm' => 500, 'depth_cm' => 400]);
        $this->rack->update(['pos_x_cm' => 100, 'pos_y_cm' => 120, 'rotation' => 180, 'width_cm' => 80, 'max_load_kg' => 600]);
        $rack2 = Location::create(['customer_id' => $this->customer->id, 'site_id' => $this->site->id, 'parent_id' => $serverRoom->id, 'type' => 'rack', 'name' => 'Rack 2']);

        $this->switch->update(['rack_position' => 20, 'power_w' => 120, 'weight_kg' => 5]);
        $this->patchpanel->update(['rack_position' => 22]);
        $pduA = Device::factory()->in($this->rack)->type('pdu')->create(['name' => 'PDU-A', 'phase' => 'L1']);
        $pduB = Device::factory()->in($this->rack)->type('pdu')->create(['name' => 'PDU-B', 'phase' => 'L2']);
        $server = Device::factory()->in($rack2)->type('server')->create(['name' => 'SRV-1', 'rack_position' => 10, 'rack_units' => 2, 'power_w' => 400, 'weight_kg' => 20]);
        $nas = Device::factory()->in($rack2)->type('storage')->create(['name' => 'NAS', 'rack_position' => 5, 'power_w' => 60, 'phase' => '3P']);
        Device::factory()->in($rack2)->type('server')->create(['name' => 'ALT', 'power_w' => 50]);   // ohne HE, ohne Einspeisung

        // Switch redundant an PDU-A (L1) und PDU-B (L2), Server nur an PDU-A
        $this->cable($this->powerPort($this->switch, 'PSU1', 'c14'), $this->powerPort($pduA, 'OUT 1', 'c13'));
        $this->cable($this->powerPort($this->switch, 'PSU2', 'c14'), $this->powerPort($pduB, 'OUT 1', 'c13'));
        $this->cable($this->powerPort($server, 'PSU1', 'c14'), $this->powerPort($pduA, 'OUT 2', 'c13'));
        // Daten: Switch ↔ Patchpanel (im Rack), Switch ↔ Server (zwischen Racks), Switch ↔ Gerät in anderem Raum
        $this->cable($this->port($this->switch, 'Port 1')->id, $this->port($this->patchpanel, '1.4/G.13')->id);
        $sfp = $server->ports()->create(['name' => 'eth0', 'type' => 'sfp'])->id;
        $this->cable($this->switch->ports()->create(['name' => 'SFP 1', 'type' => 'sfp'])->id, $sfp);
        $pc = Device::factory()->in($this->room)->type('desktop')->withPorts(['eth0'])->create(['name' => 'PC-1']);
        $this->cable($this->port($this->switch, 'Port 2')->id, $pc->ports()->first()->id);

        $data = $this->actingAs($this->technician())->getJson("/api/v1/locations/{$serverRoom->id}/scene")->assertOk()->json('data');

        $this->assertSame(['width_cm' => 500, 'depth_cm' => 400, 'given' => true], $data['room']);
        [$r1, $r2] = $data['racks'];
        $this->assertSame([100, 120, 180, 80, false], [$r1['x_cm'], $r1['y_cm'], $r1['rotation'], $r1['width_cm'], $r1['auto_position']]);
        $this->assertTrue($r2['auto_position']);
        $this->assertSame(42, $r2['units']);
        $this->assertSame(['PP-A1', 'SW-CORE-01'], array_column($r1['devices'], 'name'));
        $this->assertSame(['PDU-A', 'PDU-B'], array_column($r1['unplaced'], 'name'));
        $devices = collect($r1['devices'])->merge($r2['devices'])->keyBy('name');
        $this->assertSame(['L1', 'L2'], $devices['SW-CORE-01']['phases']);
        $this->assertSame(['L1', 'L2', 'L3'], $devices['NAS']['phases']);

        // Leistung: Switch 120 W halb auf L1/L2; Server 400 W auf L1; NAS 3P → je 20 W; ALT ohne Phase
        $this->assertSame(['L1' => 60, 'L2' => 60, 'L3' => 0, 'unknown' => 0], $r1['power_by_phase']);
        $this->assertSame(['L1' => 420, 'L2' => 20, 'L3' => 20, 'unknown' => 50], $r2['power_by_phase']);
        $this->assertSame(510, $r2['power_w']);
        $feeds = collect($data['feeds'])->keyBy('name');
        $this->assertSame([460, 2], [$feeds['PDU-A']['load_w'], $feeds['PDU-A']['devices']]);
        $this->assertSame(60, $feeds['PDU-B']['load_w']);

        $cables = collect($data['cables']);
        $this->assertSame(['copper' => 2, 'fiber' => 1, 'power' => 3], $cables->countBy('medium')->sortKeys()->all());
        $toPc = $cables->first(fn ($c) => $c['b']['device'] === 'PC-1');
        $this->assertNull($toPc['b']['rack_id']);
        $this->assertSame('Haus A / 1. OG / 1.04', $toPc['b']['outside']);
        $this->assertSame($rack2->id, $cables->first(fn ($c) => $c['medium'] === 'fiber')['b']['rack_id']);

        // Nur Räume und Racks; Leser ohne Kundenzugriff nicht
        $this->getJson("/api/v1/locations/{$this->building->id}/scene")->assertUnprocessable();
        $this->getJson("/api/v1/locations/{$this->rack->id}/scene")->assertOk()->assertJsonCount(1, 'data.racks');
        $this->actingAs($this->reader())->getJson("/api/v1/locations/{$serverRoom->id}/scene")->assertForbidden();
    }

    public function test_layout_and_power_fields_are_saved(): void
    {
        $this->actingAs($this->technician());
        $this->patchJson("/api/v1/locations/{$this->rack->id}", ['pos_x_cm' => 50, 'pos_y_cm' => 60, 'rotation' => 90, 'width_cm' => 60, 'depth_cm' => 120])
            ->assertOk()->assertJsonPath('data.rotation', 90)->assertJsonPath('data.depth_cm', 120);
        $this->patchJson("/api/v1/locations/{$this->rack->id}", ['rotation' => 400])->assertUnprocessable();
        $this->patchJson("/api/v1/devices/{$this->switch->id}", ['power_w' => 80, 'phase' => 'L3'])->assertOk()
            ->assertJsonPath('data.power_w', 80)->assertJsonPath('data.phase', 'L3');
        $this->patchJson("/api/v1/devices/{$this->switch->id}", ['phase' => 'L4'])->assertUnprocessable();
    }
}
