<?php

namespace Modules\Network\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Network\Models\Device;
use Modules\Network\Tests\NetworkFixtures;
use Tests\TestCase;

class RackViewTest extends TestCase
{
    use NetworkFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildNetwork();
    }

    public function test_rack_occupancy_with_load_and_unplaced_devices(): void
    {
        $this->rack->update(['max_load_kg' => 50]);
        $this->switch->update(['rack_position' => 10, 'rack_units' => 1, 'weight_kg' => 4.5]);
        $this->patchpanel->update(['rack_position' => 12, 'rack_units' => 2, 'weight_kg' => 1.5]);
        Device::factory()->in($this->rack)->type('pdu')->create(['name' => 'PDU-A', 'rack_position' => null, 'weight_kg' => 3]);

        $data = $this->actingAs($this->technician())->getJson("/api/v1/locations/{$this->rack->id}/rack")->assertOk()->json('data');
        $this->assertEquals([42, 50, 9, 3, true], [$data['rack_units'], $data['max_load_kg'], $data['load_kg'], $data['used_units'], $data['can_edit']]);
        $this->assertSame(['PP-A1', 'SW-CORE-01'], array_column($data['devices'], 'name'));   // von oben nach unten
        $this->assertSame(['PDU-A'], array_column($data['unplaced'], 'name'));
        $this->assertSame('Haus A / 1. OG / Serverraum / Rack 1', $data['path']);

        // Nur Racks, und nur mit Kundenzugriff
        $this->getJson("/api/v1/locations/{$this->room->id}/rack")->assertUnprocessable();
        $this->actingAs($this->reader())->getJson("/api/v1/locations/{$this->rack->id}/rack")->assertForbidden();
    }

    public function test_position_clash_is_rejected_on_create(): void
    {
        $this->switch->update(['rack_position' => 10, 'rack_units' => 2]);
        $this->actingAs($this->technician())->postJson("/api/v1/customers/{$this->customer->id}/devices", [
            'name' => 'SW-NEU', 'type' => 'switch', 'location_id' => $this->rack->id, 'rack_position' => 9, 'rack_units' => 2,
        ])->assertUnprocessable()->assertJsonValidationErrors('rack_position');
    }
}
