<?php

namespace Modules\Network\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Customers\Models\Customer;
use Modules\Customers\Models\Site;
use Modules\Network\Models\Connection;
use Modules\Network\Models\Device;
use Modules\Network\Models\JournalEntry;
use Modules\Network\Models\Location;
use Modules\Network\Tests\NetworkFixtures;
use Tests\TestCase;

/** record_link (docs/analyse/03 § 3.1) mit den Korrekturen B-02, B-07, B-20 */
class LinkRecorderTest extends TestCase
{
    use NetworkFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildNetwork();
        $this->actingAs($this->technician());
    }

    private function record(array $payload)
    {
        return $this->postJson("/api/v1/customers/{$this->customer->id}/links", $payload + ['room' => '1.04', 'source' => 'cli']);
    }

    public function test_records_double_outlet_patchpanel_and_switch_in_one_step(): void
    {
        $response = $this->record(['recorded_port' => '1.4/G.15', 'lldp' => $this->lldp('Port 2')])->assertCreated();

        $response->assertJsonPath('data.link.action', 'created')
            ->assertJsonPath('data.link.outlet.name', '1.4/G.15-16')
            ->assertJsonPath('data.link.outlet.created', true)
            ->assertJsonPath('data.link.patchpanel_port.name', '1.4/G.15')
            ->assertJsonPath('data.link.reserved_outlet_ports', ['1.4/G.16'])
            ->assertJsonPath('data.link.cable_type', 'Cat 6a')
            ->assertJsonPath('data.switch_link.action', 'created')
            ->assertJsonPath('data.switch_link.switch_port.name', 'Port 2')
            ->assertJsonPath('data.switch_link.matched_by', 'chassis_mac');

        $outlet = Device::where('type', 'net_outlet')->sole();
        $this->assertSame($this->room->id, $outlet->location_id);
        $this->assertSame(['1.4/G.15', '1.4/G.16'], $outlet->ports()->pluck('name')->all());
        $this->assertSame(2, Connection::count());
        $this->assertSame('link_recorded', JournalEntry::sole()->action);
        $this->assertSame('cli', JournalEntry::sole()->source);
    }

    public function test_recording_again_matches_existing_connections(): void
    {
        $this->record(['recorded_port' => '1.4/G.15', 'lldp' => $this->lldp()])->assertCreated();
        $this->record(['recorded_port' => '1.4/G.15', 'lldp' => $this->lldp()])->assertCreated()
            ->assertJsonPath('data.link.action', 'matched')
            ->assertJsonPath('data.link.outlet.created', false)
            ->assertJsonPath('data.switch_link.action', 'matched')
            ->assertJsonPath('data.requires_force', false);

        $this->assertSame(2, Connection::count());
        $this->assertSame(1, Device::where('type', 'net_outlet')->count());
    }

    public function test_conflict_without_force_is_rejected_and_changes_nothing(): void
    {
        $this->record(['recorded_port' => '1.4/G.15', 'lldp' => $this->lldp('Port 2')])->assertCreated();
        $before = Connection::pluck('id')->sort()->values()->all();

        // Gleiche Dose, jetzt Port 3 (B-07: in DEV wurde ohne --force trotzdem ersetzt)
        $this->record(['recorded_port' => '1.4/G.15', 'lldp' => $this->lldp('Port 3')])
            ->assertStatus(409)
            ->assertJsonPath('conflicts.0.kind', 'switch')
            ->assertJsonPath('plan.switch_link.action', 'replaced');

        $this->assertSame($before, Connection::pluck('id')->sort()->values()->all());
        $this->assertTrue(Connection::where('port_b_id', $this->port($this->switch, 'Port 2')->id)->exists());
    }

    public function test_dry_run_returns_the_plan_without_writing(): void
    {
        $this->record(['recorded_port' => '1.4/G.15', 'lldp' => $this->lldp('Port 2')])->assertCreated();
        $journal = JournalEntry::count();

        $this->record(['recorded_port' => '1.4/G.15', 'lldp' => $this->lldp('Port 3'), 'dry_run' => true])
            ->assertOk()
            ->assertJsonPath('data.dry_run', true)
            ->assertJsonPath('data.requires_force', true)
            ->assertJsonPath('data.switch_link.action', 'replaced')
            ->assertJsonPath('data.switch_link.replaced.0.between', ['PP-A1 1.4/G.15', 'SW-CORE-01 Port 2']);

        $this->assertTrue(Connection::where('port_b_id', $this->port($this->switch, 'Port 2')->id)->exists());
        $this->assertFalse(Connection::where('port_b_id', $this->port($this->switch, 'Port 3')->id)->exists());
        $this->assertSame($journal, JournalEntry::count());
    }

    public function test_force_replaces_only_the_conflicting_leg(): void
    {
        $this->record(['recorded_port' => '1.4/G.15', 'lldp' => $this->lldp('Port 2')])->assertCreated();
        $outletLink = Connection::where('port_a_id', $this->port($this->patchpanel, '1.4/G.15')->id)
            ->whereHas('portB.device', fn ($q) => $q->where('type', 'net_outlet'))->sole();

        $this->record(['recorded_port' => '1.4/G.15', 'lldp' => $this->lldp('Port 3'), 'force' => true])->assertCreated()
            ->assertJsonPath('data.switch_link.action', 'replaced')
            ->assertJsonPath('data.link.action', 'matched');

        $this->assertNotNull($outletLink->fresh(), 'Das Bein zur Dose bleibt erhalten');
        $this->assertFalse(Connection::where('port_b_id', $this->port($this->switch, 'Port 2')->id)->exists());
        $this->assertTrue(Connection::where('port_b_id', $this->port($this->switch, 'Port 3')->id)->exists());
    }

    public function test_switch_port_is_resolved_on_the_right_stack_member(): void
    {
        $u1 = Device::factory()->in($this->rack)->type('switch')->withPorts(['GE1/0/1', 'GE1/0/2'])
            ->create(['name' => 'STACK-U1', 'stack_group' => 'stack-a', 'stack_unit' => 1, 'mac_address' => '11:22:33:44:55:66']);
        $u2 = Device::factory()->in($this->rack)->type('switch')->withPorts(['GE2/0/1', 'GE2/0/2'])
            ->create(['name' => 'STACK-U2', 'stack_group' => 'stack-a', 'stack_unit' => 2]);

        $this->record(['recorded_port' => '1.4/G.13', 'lldp' => ['chassis_id' => '11:22:33:44:55:66', 'port_id' => 'GE2/0/2']])
            ->assertCreated()
            ->assertJsonPath('data.switch_link.switch.name', 'STACK-U2')
            ->assertJsonPath('data.switch_link.switch_port.name', 'GE2/0/2');
        $this->assertTrue(Connection::where('port_b_id', $this->port($u2, 'GE2/0/2')->id)->exists());
        $this->assertNotNull($u1);
    }

    public function test_end_device_is_linked_with_mac_and_reused_by_mac(): void
    {
        $this->record(['recorded_port' => '1.4/G.15', 'expected_device' => ['name' => 'NB-Meier', 'type' => 'notebook', 'mac' => 'aa:bb:cc:dd:ee:ff']])
            ->assertCreated()
            ->assertJsonPath('data.end_device.created', true)
            ->assertJsonPath('data.end_device.action', 'created');
        $notebook = Device::where('name', 'NB-Meier')->sole();
        $this->assertSame('AA:BB:CC:DD:EE:FF', $notebook->ports()->sole()->mac_address);
        $connection = Connection::where('port_b_id', $notebook->ports()->sole()->id)->sole();
        $this->assertSame($connection->port_a_id, $connection->expected_port_a_id, 'Ist und Soll sind gleich');

        // Gleiches Gerät an der zweiten Dosenbuchse: per MAC wiederverwendet, alte Verbindung ersetzt
        $this->record(['recorded_port' => '1.4/G.16', 'expected_device' => ['name' => 'Notebook', 'mac' => 'AA-BB-CC-DD-EE-FF'], 'force' => true])
            ->assertCreated()
            ->assertJsonPath('data.end_device.created', false)
            ->assertJsonPath('data.end_device.id', $notebook->id)
            ->assertJsonPath('data.end_device.action', 'replaced');
        $this->assertSame(1, Connection::where('port_b_id', $notebook->ports()->sole()->id)->count());
    }

    public function test_room_is_resolved_per_customer_and_type(): void
    {
        // Gleicher Raumname bei einem anderen Kunden und ein Rack „1.04“ beim selben Kunden (B-20)
        $other = Customer::factory()->create();
        $site = Site::factory()->create(['customer_id' => $other->id]);
        Location::create(['customer_id' => $other->id, 'site_id' => $site->id, 'type' => 'room', 'name' => '1.04']);
        $this->location('rack', '1.04', $this->room);

        $this->record(['recorded_port' => '1.4/G.15'])->assertCreated()->assertJsonPath('data.room.id', $this->room->id);
    }

    public function test_ambiguous_room_requires_site_or_room_id(): void
    {
        $site2 = Site::factory()->create(['customer_id' => $this->customer->id, 'name' => 'Lager']);
        $other = Location::create(['customer_id' => $this->customer->id, 'site_id' => $site2->id, 'type' => 'room', 'name' => '1.04']);

        $this->record(['recorded_port' => '1.4/G.15'])->assertStatus(409)->assertJsonCount(2, 'candidates');
        $this->record(['recorded_port' => '1.4/G.15', 'site_id' => $this->site->id])->assertCreated();
        $this->assertNotNull($other);
    }

    public function test_patchpanel_in_the_same_building_wins(): void
    {
        $houseB = $this->location('building', 'Haus B');
        $roomB = $this->location('room', 'B.01', $houseB);
        Device::factory()->in($roomB)->type('patchpanel')->withPorts(['1.4/G.15'])->create(['name' => 'PP-B1']);

        $this->record(['recorded_port' => '1.4/G.15'])->assertCreated()->assertJsonPath('data.link.patchpanel.name', 'PP-A1');
        $this->postJson("/api/v1/customers/{$this->customer->id}/links", ['room' => 'B.01', 'recorded_port' => '1.4/G.15'])
            ->assertCreated()->assertJsonPath('data.link.patchpanel.name', 'PP-B1')->assertJsonPath('data.link.outlet.created', true);
        // Gleichnamige Dose im anderen Gebäude ist eine andere Dose (DEV hätte sie verschoben)
        $this->assertSame(2, Device::where('type', 'net_outlet')->count());
    }

    public function test_errors_are_explicit(): void
    {
        $this->record(['recorded_port' => '9.9/Z.01'])->assertNotFound()->assertJsonPath('message', 'Kein Patchpanel-Port zu dieser Dose gefunden.');
        $this->record(['recorded_port' => '1.4/G.15', 'lldp' => ['sys_name' => 'UNBEKANNT', 'port_id' => '1']])->assertNotFound();
        $this->record(['recorded_port' => '1.4/G.15', 'room' => 'Gibt es nicht'])->assertNotFound();
        $this->assertSame(0, Connection::count(), 'Fehler hinterlassen keine Teildaten (B-02)');
        $this->assertSame(0, Device::where('type', 'net_outlet')->count());
    }

    public function test_cable_type_comes_from_the_site(): void
    {
        $this->site->update(['default_cable_type' => 'Cat 7']);
        $this->record(['recorded_port' => '1.4/G.15'])->assertCreated()->assertJsonPath('data.link.cable_type', 'Cat 7');
        $this->record(['recorded_port' => '1.4/G.13', 'cable_type' => 'Cat 5e'])->assertCreated()->assertJsonPath('data.link.cable_type', 'Cat 5e');
    }

    public function test_readers_and_foreign_users_cannot_record(): void
    {
        $reader = $this->reader();
        $reader->customers()->attach($this->customer);
        $this->actingAs($reader)->postJson("/api/v1/customers/{$this->customer->id}/links", ['recorded_port' => '1.4/G.15'])->assertForbidden();

        $scoped = $this->technician();
        $scoped->revokePermissionTo('customers.view-all');
        $scoped->syncRoles([]);
        $scoped->givePermissionTo('network.write');
        $this->actingAs($scoped)->postJson("/api/v1/customers/{$this->customer->id}/links", ['recorded_port' => '1.4/G.15'])->assertForbidden();
    }
}
