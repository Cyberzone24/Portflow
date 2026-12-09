<?php

namespace Modules\Network\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Modules\Customers\Models\Customer;
use Modules\Network\Models\Connection;
use Modules\Network\Models\Device;
use Modules\Network\Models\IpRange;
use Modules\Network\Models\JournalEntry;
use Modules\Network\Models\Location;
use Modules\Network\Models\Vlan;
use Modules\Network\Services\Exchange\Csv;
use Modules\Network\Services\Exchange\Schema;
use Modules\Network\Tests\NetworkFixtures;
use Tests\TestCase;

class ExchangeTest extends TestCase
{
    use NetworkFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildNetwork();
    }

    public function test_schema_examples_match_columns(): void
    {
        $this->actingAs($this->reader());
        $schema = $this->getJson('/api/v1/network/exchange-schema')->assertOk()->json('data');
        $this->assertSame(array_keys(Schema::ENTITIES), array_column($schema, 'entity'));
        foreach ($schema as $entity) {
            $this->assertSame(array_column($entity['columns'], 'name'), array_keys($entity['example']));
        }
    }

    public function test_csv_export_uses_readable_references(): void
    {
        $p1 = $this->port($this->switch, 'Port 1');
        $pp = $this->port($this->patchpanel, '1.4/G.15');
        Connection::factory()->between($p1, $pp)->create(['expected_port_a_id' => $p1->id, 'expected_port_b_id' => $pp->id, 'cable_name' => 'K-1']);
        $p1->vlans()->createMany([['vlan' => 20, 'tagged' => false, 'is_expected' => true], ['vlan' => 30, 'tagged' => true, 'is_expected' => true]]);

        $this->actingAs($this->technician());
        $devices = $this->get("/api/v1/customers/{$this->customer->id}/export?format=csv&entity=devices")->assertOk();
        $this->assertStringContainsString('attachment;', $devices->headers->get('Content-Disposition'));
        $rows = array_values(Csv::read($devices->getContent()));
        $this->assertSame('Haus A / 1. OG / Serverraum / Rack 1', collect($rows)->firstWhere('name', 'SW-CORE-01')['location']);

        $ports = collect(Csv::read($this->get("/api/v1/customers/{$this->customer->id}/export?format=csv&entity=ports")->getContent()));
        $this->assertSame('20u 30t', $ports->first(fn ($r) => $r['device'] === 'SW-CORE-01' && $r['name'] === 'Port 1')['expected_vlans']);

        $conn = array_values(Csv::read($this->get("/api/v1/customers/{$this->customer->id}/export?format=csv&entity=connections")->getContent()))[0];
        $this->assertSame(['SW-CORE-01', 'Port 1', 'PP-A1', '1.4/G.15', 'K-1'], [$conn['a_device'], $conn['a_port'], $conn['b_device'], $conn['b_port'], $conn['cable_name']]);
        $this->assertSame('SW-CORE-01', $conn['expected_a_device']);

        $this->getJson("/api/v1/customers/{$this->customer->id}/export?format=csv")->assertUnprocessable()->assertJsonValidationErrors('entity');
    }

    public function test_json_round_trip_into_other_customer(): void
    {
        $p1 = $this->port($this->switch, 'Port 1');
        $pp = $this->port($this->patchpanel, '1.4/G.15');
        Connection::factory()->between($p1, $pp)->create(['expected_port_a_id' => $p1->id, 'expected_port_b_id' => $pp->id]);
        $vlan = Vlan::create(['customer_id' => $this->customer->id, 'vid' => 20, 'name' => 'Clients']);
        IpRange::create(['customer_id' => $this->customer->id, 'vlan_id' => $vlan->id, 'cidr' => '192.168.20.0/24', 'gateway' => '192.168.20.1']);

        $this->actingAs($this->technician());
        $doc = $this->getJson("/api/v1/customers/{$this->customer->id}/export")->assertOk()->json();
        $this->assertSame(Schema::FORMAT, $doc['format']);

        // In einen anderen Kunden mit gleichnamigem Standort: ids passen nicht → ohne ids übernehmen
        $other = Customer::factory()->create();
        $other->sites()->create(['name' => 'Zentrale', 'is_primary' => true]);
        foreach (array_keys(Schema::ENTITIES) as $entity) {
            $doc[$entity] = array_map(fn ($row) => array_diff_key($row, ['id' => 1]), $doc[$entity]);
        }
        $url = "/api/v1/customers/{$other->id}/import";
        $content = json_encode($doc);

        $preview = $this->postJson($url, ['content' => $content])->assertOk()->json('data');
        $this->assertFalse($preview['applied']);
        $this->assertSame(0, $preview['errors']);
        $this->assertSame(5, $preview['summary']['locations']['created']);
        $this->assertSame(0, Device::query()->where('customer_id', $other->id)->count(), 'Vorschau speichert nichts');

        $applied = $this->postJson($url, ['content' => $content, 'apply' => true])->assertOk()->json('data');
        $this->assertTrue($applied['applied']);
        $this->assertSame(2, Device::query()->where('customer_id', $other->id)->count());
        $this->assertSame(12, $applied['summary']['ports']['created']);
        $copy = Connection::query()->where('customer_id', $other->id)->with('portA.device')->sole();
        $this->assertSame('SW-CORE-01', $copy->portA->device->name);
        $this->assertSame('Rack 1', Device::query()->where('customer_id', $other->id)->where('name', 'PP-A1')->sole()->location->name);
        $this->assertNotNull(IpRange::query()->where('customer_id', $other->id)->where('cidr', '192.168.20.0/24')->sole()->vlan_id);
        $this->assertTrue(JournalEntry::query()->where('customer_id', $other->id)->where('action', 'import')->exists());

        // Zweiter Lauf: nichts mehr zu tun
        $again = $this->postJson($url, ['content' => $content])->json('data');
        $this->assertSame(0, $again['summary']['devices']['created'] + $again['summary']['devices']['updated']);
        $this->assertSame(1, $again['summary']['connections']['unchanged']);
    }

    public function test_csv_import_updates_and_reports_errors_per_row_without_saving(): void
    {
        $this->actingAs($this->technician());
        $url = "/api/v1/customers/{$this->customer->id}/import";
        $csv = "name;type;location;serial;mgmt_ip\n"
            ."SW-CORE-01;switch;Haus A / 1. OG / Serverraum / Rack 1;SN-NEU;10.0.0.2\n"
            ."SW-NEU;switch;Haus B;;\n"
            ."SW-IP;switch;;;keine-ip\n"
            ."AP-01;access_point;haus a / 1. og / 1.04;;\n";
        $file = UploadedFile::fake()->createWithContent('geraete.csv', $csv);

        $result = $this->post($url, ['file' => $file, 'entity' => 'devices', 'apply' => 1], ['Accept' => 'application/json'])
            ->assertUnprocessable()->json('data');
        $this->assertFalse($result['applied']);
        $this->assertSame(2, $result['errors']);
        $errors = collect($result['rows'])->where('action', 'error')->keyBy('line');
        $this->assertStringContainsString('Haus B', $errors[3]['errors'][0]);
        $this->assertSame(4, $errors->keys()->last());
        $this->assertSame(['serial', 'mgmt_ip'], collect($result['rows'])->firstWhere('line', 2)['changes']);
        $this->assertNull($this->switch->fresh()->serial, 'Bei Fehlern wird nichts gespeichert');

        // Fehlerhafte Zeilen entfernt: übernommen; Ort ohne Groß-/Kleinschreibung gefunden
        $ok = "name;type;location;serial;mgmt_ip\nSW-CORE-01;switch;Haus A / 1. OG / Serverraum / Rack 1;SN-NEU;10.0.0.2\nAP-01;access_point;haus a / 1. og / 1.04;;\n";
        $this->post($url, ['content' => $ok, 'entity' => 'devices', 'apply' => 1], ['Accept' => 'application/json'])->assertOk()
            ->assertJsonPath('data.summary.devices', ['created' => 1, 'updated' => 1, 'unchanged' => 0, 'errors' => 0]);
        $this->assertSame('SN-NEU', $this->switch->fresh()->serial);
        $this->assertSame($this->room->id, Device::query()->where('name', 'AP-01')->sole()->location_id);
    }

    public function test_ports_locations_and_connections_validate_references(): void
    {
        $this->actingAs($this->technician());
        $url = "/api/v1/customers/{$this->customer->id}/import";

        $this->postJson($url, ['entity' => 'locations', 'content' => "path;type\nHaus A / 1. OG / Lager;room\nHaus A / Keller / Technik;room\nHaus C;floor\n"])
            ->assertOk()->assertJsonPath('data.errors', 2)->assertJsonPath('data.summary.locations.created', 1);

        $ports = "device;name;expected_vlans;poe\nSW-CORE-01;Port 1;10u 20t;ja\nSW-CORE-01;Port 9;;nein\nSW-CORE-01;Port 2;10u 20u;\nGIBTS-NICHT;1;;\n";
        $result = $this->postJson($url, ['entity' => 'ports', 'content' => $ports])->assertOk()->json('data');
        $this->assertSame(2, $result['errors']);
        $this->assertSame(['created' => 1, 'updated' => 1, 'unchanged' => 0, 'errors' => 2], $result['summary']['ports']);

        $conns = "a_device;a_port;b_device;b_port\nSW-CORE-01;Port 1;PP-A1;1.4/G.15\nSW-CORE-01;Port 1;PP-A1;1.4/G.16\nSW-CORE-01;Port 3;;\n";
        $result = $this->postJson($url, ['entity' => 'connections', 'content' => $conns, 'apply' => true])->assertUnprocessable()->json('data');
        $messages = collect($result['rows'])->where('action', 'error')->pluck('errors')->flatten()->implode(' ');
        $this->assertStringContainsString('schon verbunden', $messages);
        $this->assertStringContainsString('zwei Enden', $messages);
        $this->assertSame(0, Connection::query()->count());
    }

    public function test_round_trip_with_duplicate_device_names_uses_ids(): void
    {
        $twin = Device::factory()->in($this->room)->type('switch')->withPorts(['Port 1', 'Port 2'])->create(['name' => 'SW-CORE-01']);
        $p1 = $this->port($twin, 'Port 1');
        Connection::factory()->between($p1, $this->port($this->patchpanel, '1.4/G.13'))->create();

        $this->actingAs($this->technician());
        $doc = $this->getJson("/api/v1/customers/{$this->customer->id}/export")->json();
        $result = $this->postJson("/api/v1/customers/{$this->customer->id}/import", ['content' => json_encode($doc)])->assertOk()->json('data');
        $this->assertSame(0, $result['errors']);
        $this->assertSame(1, $result['summary']['connections']['unchanged']);

        // Ohne id ist der Name mehrdeutig
        $this->postJson("/api/v1/customers/{$this->customer->id}/import", ['entity' => 'ports', 'content' => "device;name;poe\nSW-CORE-01;Port 1;ja\n"])
            ->assertOk()->assertJsonPath('data.rows.0.errors.0', 'Gerät „SW-CORE-01“ ist nicht eindeutig; Spalte id verwenden.');
    }

    public function test_import_needs_write_permission_and_rejects_bad_input(): void
    {
        $url = "/api/v1/customers/{$this->customer->id}/import";
        $this->actingAs($this->reader())->getJson("/api/v1/customers/{$this->customer->id}/export")->assertForbidden();
        $this->actingAs($this->reader())->postJson($url, ['entity' => 'vlans', 'content' => "vid;name\n10;Mgmt\n"])->assertForbidden();

        $this->actingAs($this->technician());
        $this->postJson($url, ['content' => "vid;name\n10;Mgmt\n"])->assertUnprocessable()->assertJsonPath('message', 'Für CSV bitte den Bereich wählen (z. B. Geräte).');
        $this->postJson($url, ['content' => '{"format":"netbox"}'])->assertUnprocessable();
        $this->postJson($url, ['entity' => 'vlans', 'content' => "vid;name;farbe\n10;Mgmt;rot\n"])->assertOk()
            ->assertJsonPath('data.rows.0.errors.0', 'Unbekannte Spalten: farbe');
        $this->postJson($url, ['entity' => 'vlans', 'content' => "vid;name\n10;Mgmt\n10;Doppelt\n", 'apply' => true])->assertUnprocessable()
            ->assertJsonPath('data.rows.0.errors.0', 'Doppelt in der Datei (wie Zeile 2).');
        $this->assertSame(0, Vlan::query()->count());
        $this->postJson($url, ['entity' => 'vlans', 'content' => '[{"vid": 10, "name": "Mgmt"}]', 'apply' => true])->assertOk();
        $this->assertSame('Mgmt', Vlan::query()->sole()->name);
        $this->assertSame(5, Location::query()->count());
    }
}
