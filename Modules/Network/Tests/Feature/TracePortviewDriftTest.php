<?php

namespace Modules\Network\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Network\Models\Connection;
use Modules\Network\Models\Device;
use Modules\Network\Models\DevicePort;
use Modules\Network\Services\Exchange\Csv;
use Modules\Network\Tests\NetworkFixtures;
use Tests\TestCase;

class TracePortviewDriftTest extends TestCase
{
    use NetworkFixtures, RefreshDatabase;

    private Device $outlet;

    private Device $notebook;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildNetwork();
        $this->actingAs($this->technician());

        // Switch Port 1 ↔ PP 1.4/G.15 ↔ Dose 1.4/G.15 ↔ Notebook eth0
        $this->outlet = Device::factory()->in($this->room)->type('net_outlet')->withPorts(['1.4/G.15', '1.4/G.16'])->create(['name' => '1.4/G.15-16']);
        $this->notebook = Device::factory()->in($this->room)->type('notebook')->withPorts(['eth0'])->create(['name' => 'NB-Meier']);
        $this->connect($this->port($this->switch, 'Port 1'), $this->port($this->patchpanel, '1.4/G.15'));
        $this->connect($this->port($this->patchpanel, '1.4/G.15'), $this->port($this->outlet, '1.4/G.15'));
        $this->connect($this->port($this->outlet, '1.4/G.15'), $this->port($this->notebook, 'eth0'));
        // Teilkette: Switch Port 2 ↔ PP 1.4/G.13 ohne Dose (B-12)
        $this->connect($this->port($this->switch, 'Port 2'), $this->port($this->patchpanel, '1.4/G.13'));
    }

    private function connect(DevicePort $a, DevicePort $b, bool $expected = false): Connection
    {
        return Connection::factory()->between($a, $b, $expected)->create();
    }

    public function test_trace_walks_through_passthroughs_to_the_endpoint(): void
    {
        $response = $this->getJson('/api/v1/ports/'.$this->port($this->switch, 'Port 1')->id.'/trace')->assertOk();
        $branch = $response->json('data.branches.0');

        $this->assertSame(['1.4/G.15', '1.4/G.15', 'eth0'], array_column(array_column($branch, 'port'), 'name'));
        $this->assertSame('NB-Meier', $branch[2]['port']['device']['name']);
        $this->assertTrue($branch[2]['endpoint']);
        $this->assertSame('Haus A / 1. OG / 1.04', $branch[2]['port']['device']['location']);

        // Vom Patchpanel aus: zwei Äste (Switch und Endgerät)
        $fromPp = $this->getJson('/api/v1/ports/'.$this->port($this->patchpanel, '1.4/G.15')->id.'/trace')->json('data.branches');
        $this->assertCount(2, $fromPp);
    }

    public function test_trace_stops_on_cycles_and_dead_ends(): void
    {
        // Dose 1.4/G.16 ↔ PP 1.4/G.16 ↔ Dose 1.4/G.16 wäre ein Zyklus über eine zweite Verbindung
        $pp16 = $this->port($this->patchpanel, '1.4/G.16');
        $o16 = $this->port($this->outlet, '1.4/G.16');
        $this->connect($pp16, $o16);
        $this->connect($o16, $pp16);

        $branches = $this->getJson("/api/v1/ports/{$pp16->id}/trace")->assertOk()->json('data.branches');
        $stops = collect($branches)->map(fn ($b) => end($b)['stop'] ?? null)->filter()->values()->all();
        $this->assertContains('cycle', $stops);
    }

    public function test_planned_connections_are_used_only_without_actual_ends(): void
    {
        $nb2 = Device::factory()->in($this->room)->type('desktop')->withPorts(['eth0'])->create(['name' => 'PC-Plan']);
        $this->connect($this->port($this->outlet, '1.4/G.16'), $this->port($nb2, 'eth0'), expected: true);

        $branches = $this->getJson('/api/v1/ports/'.$this->port($nb2, 'eth0')->id.'/trace')->json('data.branches');
        $this->assertTrue($branches[0][0]['cable']['planned_only']);
        $this->assertCount(0, $this->getJson('/api/v1/ports/'.$this->port($nb2, 'eth0')->id.'/trace?prefer_expected=0')->json('data.branches'));
    }

    public function test_portview_shows_complete_partial_and_unlinked_chains(): void
    {
        // Untagged-VLAN am Switch-Port: Ist vor Soll (#26)
        $this->port($this->switch, 'Port 1')->vlans()->createMany([
            ['vlan' => 10, 'tagged' => false, 'is_expected' => true],
            ['vlan' => 20, 'tagged' => false, 'is_expected' => false],
        ]);
        $this->port($this->switch, 'Port 2')->vlans()->create(['vlan' => 30, 'tagged' => false, 'is_expected' => true]);
        $rows = collect($this->getJson("/api/v1/customers/{$this->customer->id}/portview")->assertOk()->json('data'));

        $complete = $rows->firstWhere('outlet.name', '1.4/G.15');
        $this->assertSame('complete', $complete['state']);
        $this->assertSame('1.4/G.15', $complete['patchpanel']['name']);
        $this->assertSame('Port 1', $complete['switch']['name']);
        $this->assertSame(20, $complete['switch']['vlan']);
        $this->assertSame('NB-Meier', $complete['end_device']['device']['name']);

        $partial = $rows->first(fn ($r) => ($r['patchpanel']['name'] ?? null) === '1.4/G.13');
        $this->assertSame('partial', $partial['state']);
        $this->assertSame('Port 2', $partial['switch']['name'], 'B-12: Teilkette zeigt PP und Switch');
        $this->assertSame(30, $partial['switch']['vlan']);

        $this->assertSame('unlinked', $rows->firstWhere('outlet.name', '1.4/G.16')['state']);

        $filtered = $this->getJson("/api/v1/customers/{$this->customer->id}/portview?state=complete&q=meier")->json();
        $this->assertSame(1, $filtered['meta']['total']);
        $inRoom = $this->getJson("/api/v1/customers/{$this->customer->id}/portview?location_id={$this->room->id}")->json('meta.total');
        $this->assertSame(2, $inRoom, 'Nur Dosen im Raum');
    }

    public function test_portview_details_sorting_summary_and_csv(): void
    {
        $p1 = $this->port($this->switch, 'Port 1');
        $p1->update(['speed' => 1000, 'oper_status' => 'up', 'poe' => true]);
        $p1->vlans()->createMany([
            ['vlan' => 10, 'tagged' => false, 'is_expected' => true],
            ['vlan' => 20, 'tagged' => false, 'is_expected' => false],
            ['vlan' => 30, 'tagged' => true, 'is_expected' => false],
        ]);
        $this->port($this->switch, 'Port 2')->vlans()->create(['vlan' => 5, 'tagged' => false, 'is_expected' => true]);
        $p1->nodes()->create(['mac_address' => 'AA:BB:CC:11:22:33', 'ip' => '10.0.20.15', 'hostname' => 'nb-meier', 'vlan' => 20, 'source' => 'unifi', 'first_seen_at' => now(), 'last_seen_at' => now()]);
        $url = "/api/v1/customers/{$this->customer->id}/portview";

        $data = $this->getJson($url)->assertOk()->json();
        $this->assertSame(['complete' => 1, 'partial' => 1, 'unlinked' => 1], $data['summary']);
        $row = collect($data['data'])->firstWhere('outlet.name', '1.4/G.15');
        $this->assertSame([20, [30], 'observed', true, 1000, true], [$row['switch']['vlan'], $row['switch']['tagged'], $row['switch']['vlan_source'], $row['switch']['vlan_mismatch'], $row['switch']['speed'], $row['switch']['poe']]);
        $this->assertSame('nb-meier', $row['clients'][0]['hostname']);

        // Suche nach IP eines gesehenen Clients; Zähler bleiben bei Zustandsfilter vollständig
        $this->assertSame(1, $this->getJson("{$url}?q=10.0.20.15")->json('meta.total'));
        $this->assertSame(['complete' => 1, 'partial' => 1, 'unlinked' => 1], $this->getJson("{$url}?state=partial")->json('summary'));

        // Sortierung nach VLAN: 5 vor 20, ohne Switch am Ende; absteigend umgekehrt, ohne Switch weiter am Ende
        $this->assertSame([5, 20, null], array_map(fn ($r) => $r['switch']['vlan'] ?? null, $this->getJson("{$url}?sort=vlan")->json('data')));
        $this->assertSame([20, 5, null], array_map(fn ($r) => $r['switch']['vlan'] ?? null, $this->getJson("{$url}?sort=vlan&order=desc")->json('data')));
        $this->assertSame(['Port 1', 'Port 2'], array_slice(array_map(fn ($r) => $r['switch']['name'] ?? null, $this->getJson("{$url}?sort=switch")->json('data')), 0, 2));
        $this->getJson("{$url}?sort=quatsch")->assertUnprocessable();

        $csv = $this->get("{$url}?format=csv&sort=vlan")->assertOk();
        $this->assertStringContainsString('attachment;', $csv->headers->get('Content-Disposition'));
        $lines = array_values(Csv::read($csv->getContent()));
        $this->assertCount(3, $lines);
        $this->assertSame(['1.4/G.15', '20', '30', 'nb-meier', 'vollständig'], [$lines[1]['dose'], $lines[1]['vlan untagged'], $lines[1]['vlan tagged'], $lines[1]['clients'], $lines[1]['kette']]);
    }

    public function test_portview_filters_by_cable_type_and_port_type(): void
    {
        Connection::query()->update(['cable_type' => 'Cat 6a']);
        Connection::query()->whereIn('port_a_id', [$this->port($this->switch, 'Port 2')->id])->orWhereIn('port_b_id', [$this->port($this->switch, 'Port 2')->id])
            ->update(['cable_type' => 'Cat 7']);
        // LWL-Dose: erscheint nur mit port_type=fiber bzw. all (#28)
        $fiber = Device::factory()->in($this->room)->type('net_outlet')->create(['name' => 'LWL-1']);
        $fiber->ports()->create(['name' => 'LC1', 'type' => 'lc', 'sort' => 1]);
        $url = "/api/v1/customers/{$this->customer->id}/portview";

        $all = $this->getJson($url)->assertOk()->json();
        $this->assertSame(['Cat 6a', 'Cat 7'], $all['cable_types']);
        $this->assertNull(collect($all['data'])->firstWhere('outlet.name', 'LC1'), 'Standard: nur RJ45');

        $cat7 = $this->getJson("{$url}?cable_type=cat%207")->json();
        $this->assertSame(1, $cat7['meta']['total']);
        $this->assertSame('1.4/G.13', $cat7['data'][0]['patchpanel']['name']);
        $this->assertSame(['Cat 6a', 'Cat 7'], $cat7['cable_types'], 'Auswahl bleibt vollständig');
        $this->assertSame('unlinked', $this->getJson("{$url}?cable_type=-")->json('data.0.state'), 'Ohne Kabel');

        $this->assertSame(['LC1'], collect($this->getJson("{$url}?port_type=fiber")->json('data'))->pluck('outlet.name')->all());
        $this->assertNotNull(collect($this->getJson("{$url}?port_type=all")->json('data'))->firstWhere('outlet.name', 'LC1'));
        $this->getJson("{$url}?port_type=quatsch")->assertUnprocessable();
    }

    public function test_drift_compares_observed_with_expected_and_can_be_accepted(): void
    {
        $port = $this->port($this->switch, 'Port 1');
        $port->update(['expected_speed' => 1000, 'speed' => 100, 'observed_at' => now(), 'oper_status' => 'up']);
        $port->vlans()->createMany([
            ['vlan' => 10, 'tagged' => false, 'is_expected' => true],
            ['vlan' => 20, 'tagged' => false, 'is_expected' => false],
        ]);
        // Unbeobachteter Port mit Soll: keine Wert-Drift, nur Hinweis „nie abgeglichen“
        $this->port($this->switch, 'Port 5')->update(['expected_speed' => 1000]);

        $drift = collect($this->getJson("/api/v1/customers/{$this->customer->id}/drift")->assertOk()->json('data'));
        $classes = $drift->where('port.id', $port->id)->pluck('class')->sort()->values()->all();
        $this->assertSame(['pvid-mismatch', 'speed-mismatch'], $classes);
        $this->assertSame(['missing-scan-state'], $drift->where('port.id', $this->port($this->switch, 'Port 5')->id)->pluck('class')->values()->all());

        $this->postJson("/api/v1/ports/{$port->id}/drift/accept", ['class' => 'speed-mismatch'])->assertOk();
        $this->postJson("/api/v1/ports/{$port->id}/drift/accept", ['class' => 'pvid-mismatch'])->assertOk();
        $this->postJson("/api/v1/ports/{$port->id}/drift/accept", ['class' => 'neighbor-missing'])->assertUnprocessable();
        $this->assertSame(100, $port->fresh()->expected_speed);
        $this->assertEmpty(collect($this->getJson("/api/v1/customers/{$this->customer->id}/drift")->json('data'))->where('port.id', $port->id)->all());
    }

    public function test_neighbor_is_compared_with_the_endpoint_behind_the_patchpanel(): void
    {
        // Uplink: SW-CORE-01 Port 8 ↔ PP 1.4/G.14 ↔ SW-ACCESS Port 24
        $access = Device::factory()->in($this->rack)->type('switch')->withPorts(['Port 24'])->create(['name' => 'SW-ACCESS']);
        $p8 = $this->port($this->switch, 'Port 8');
        $this->connect($p8, $this->port($this->patchpanel, '1.4/G.14'));
        $this->connect($this->port($this->patchpanel, '1.4/G.14'), $this->port($access, 'Port 24'));
        $p8->update(['observed_at' => now(), 'oper_status' => 'up']);

        $classes = fn () => collect($this->getJson("/api/v1/customers/{$this->customer->id}/drift")->json('data'))->where('port.id', $p8->id)->pluck('class')->all();
        $this->assertSame(['neighbor-missing'], $classes());

        $neighbor = $p8->neighbors()->create(['remote_sys_name' => 'SW-ACCESS', 'remote_port_id' => 'Port 24', 'first_seen_at' => now(), 'last_seen_at' => now()]);
        $this->assertSame([], $classes(), 'Nachbar passt zum Endpunkt hinter dem Patchpanel');

        $neighbor->update(['remote_port_id' => 'Port 23']);
        $this->assertSame(['neighbor-mismatch'], $classes());
    }

    public function test_orphaned_port_when_missing_in_last_observation(): void
    {
        $this->switch->update(['last_observed_at' => now()]);
        $p1 = $this->port($this->switch, 'Port 1');
        $p1->update(['observed_at' => now()->subDay()]);

        $drift = collect($this->getJson("/api/v1/customers/{$this->customer->id}/drift?class=orphaned-port")->json('data'));
        $this->assertTrue($drift->contains('port.id', $p1->id));
        $this->assertGreaterThanOrEqual(1, $this->getJson("/api/v1/customers/{$this->customer->id}/drift")->json('summary.orphaned-port'));
    }
}
