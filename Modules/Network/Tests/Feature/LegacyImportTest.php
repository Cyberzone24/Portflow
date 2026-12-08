<?php

namespace Modules\Network\Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\Customers\Models\Customer;
use Modules\Customers\Models\Site;
use Modules\Network\Models\Connection;
use Modules\Network\Models\Device;
use Modules\Network\Models\DevicePort;
use Modules\Network\Models\IpRange;
use Modules\Network\Models\JournalEntry;
use Modules\Network\Models\LifecycleEvent;
use Modules\Network\Models\Location;
use Modules\Network\Models\Vlan;
use Modules\Network\Services\LegacyImporter;
use Tests\TestCase;

/** Übernahme aus einer DEV-Datenbank (Schema wie DEV, als SQLite nachgebaut) */
class LegacyImportTest extends TestCase
{
    use RefreshDatabase;

    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.legacy' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]);
        DB::purge('legacy');
        $this->buildLegacySchema();
        $this->seedLegacy();
    }

    private function buildLegacySchema(): void
    {
        $s = Schema::connection('legacy');
        $uuid = fn (Blueprint $t, string ...$cols) => array_map(fn ($c) => $t->uuid($c)->nullable(), $cols);
        $s->create('metadata', function (Blueprint $t) {
            $t->uuid('uuid');
            $t->uuid('users')->nullable();
            $t->integer('status')->default(0);
            $t->string('caption')->nullable();
            $t->text('description')->nullable();
            $t->text('specification')->nullable();
            $t->string('tags')->nullable();
            $t->timestamp('created')->nullable();
            $t->timestamp('changed')->nullable();
        });
        $s->create('users', fn (Blueprint $t) => [$t->uuid('uuid'), $t->string('username')]);
        $s->create('location', fn (Blueprint $t) => [...$uuid($t, 'uuid', 'metadata', 'parent_location'), $t->float('type'), $t->text('position')->nullable(), $t->text('rotation')->nullable(), $t->text('size')->nullable()]);
        $s->create('device', fn (Blueprint $t) => [...$uuid($t, 'uuid', 'metadata', 'location', 'expected_location', 'item_group'), $t->string('serial')->nullable(), $t->string('asset')->nullable(),
            $t->string('manufacturer')->nullable(), $t->string('model')->nullable(), $t->text('type')->nullable(), $t->boolean('anc')->default(false),
            $t->text('position')->nullable(), $t->text('rotation')->nullable(), $t->text('size')->nullable(), $t->boolean('template')->default(false)]);
        $s->create('device_port', fn (Blueprint $t) => [...$uuid($t, 'uuid', 'metadata', 'device', 'device_port_ip'), $t->boolean('poe')->default(false), $t->string('mac_address')->nullable(),
            $t->float('speed')->nullable(), $t->float('expected_speed')->nullable(), $t->float('type')->default(10), $t->text('size')->nullable(), $t->text('position')->nullable(),
            $t->text('rotation')->nullable(), $t->boolean('coupling')->default(false)]);
        $s->create('device_port_ip', fn (Blueprint $t) => [$t->uuid('uuid'), $t->string('ip')->nullable(), $t->string('expected_ip')->nullable(), $t->string('hostname')->nullable(),
            $t->string('expected_hostname')->nullable(), $t->boolean('dhcp_address')->nullable(), $t->boolean('expected_dhcp_address')->nullable()]);
        $s->create('device_port_vlan', fn (Blueprint $t) => [...$uuid($t, 'uuid', 'device_port', 'vlan', 'expected_vlan'), $t->boolean('tagged')->nullable(), $t->boolean('expected_tagged')->nullable()]);
        $s->create('vlan', fn (Blueprint $t) => [...$uuid($t, 'uuid', 'metadata', 'ip_range'), $t->string('vlan')]);
        $s->create('ip_range', fn (Blueprint $t) => [...$uuid($t, 'uuid', 'metadata'), $t->string('ip_range'), $t->string('gateway')->nullable(), $t->string('broadcast')->nullable(),
            $t->text('dns_server')->nullable(), $t->text('dns_zone')->nullable(), $t->text('dhcp_server')->nullable()]);
        $s->create('connection', fn (Blueprint $t) => [...$uuid($t, 'uuid', 'metadata', 'device_port_source', 'expected_device_port_source', 'device_port_destination', 'expected_device_port_destination', 'item_group'),
            $t->string('cable_name')->nullable(), $t->string('type')->nullable(), $t->float('length')->nullable(), $t->boolean('crossover')->default(false), $t->float('speed')->nullable()]);
        $s->create('journal', fn (Blueprint $t) => [...$uuid($t, 'uuid', 'metadata', 'reference_uuid'), $t->string('reference_table')]);
        $s->create('device_lifecycle', fn (Blueprint $t) => [...$uuid($t, 'uuid', 'metadata', 'device'), $t->string('event_type'), $t->date('value_date')]);
    }

    /** Datensatz mit Metadaten anlegen, gibt die UUID zurück */
    private function add(string $table, string $key, array $values, string $caption = '', array $meta = []): string
    {
        $db = DB::connection('legacy');
        $metaId = (string) Str::uuid();
        $db->table('metadata')->insert($meta + ['uuid' => $metaId, 'caption' => $caption, 'status' => 0, 'created' => '2025-03-01 10:00:00']);

        return $this->ids[$key] = tap((string) Str::uuid(), fn ($id) => $db->table($table)->insert(['uuid' => $id, 'metadata' => $metaId] + $values));
    }

    private function seedLegacy(): void
    {
        $db = DB::connection('legacy');
        $db->table('users')->insert(['uuid' => $this->ids['user'] = (string) Str::uuid(), 'username' => 'jdoe']);

        // Region A (→ Kunde 10042) mit Komplex → Standort, Region B ohne Zuordnung
        $region = $this->add('location', 'region', ['type' => 0], 'Kunde Muster GmbH');
        $complex = $this->add('location', 'complex', ['type' => 2, 'parent_location' => $region], 'Campus Nord');
        $building = $this->add('location', 'building', ['type' => 4, 'parent_location' => $complex], 'Haus 1');
        $room = $this->add('location', 'room', ['type' => 6, 'parent_location' => $building], 'Serverraum');
        $rack = $this->add('location', 'rack', ['type' => 8, 'parent_location' => $room, 'position' => '{&quot;x&quot;:1,&quot;y&quot;:0,&quot;z&quot;:2}'], 'Rack A');
        $office = $this->add('location', 'office', ['type' => 6, 'parent_location' => $region], 'Büro 1.04');  // Raum direkt unter der Region
        $other = $this->add('location', 'other_region', ['type' => 0], 'Unbekannte AG');
        $this->add('location', 'other_room', ['type' => 6, 'parent_location' => $other], 'Lager');

        $sw1 = $this->add('device', 'sw1', ['location' => $rack, 'type' => 'switch', 'item_group' => $stack = (string) Str::uuid(), 'manufacturer' => 'Huawei', 'model' => 'S5735', 'serial' => 'SN1',
            'position' => '{"u":40}'], 'SW-CORE-U1');
        $this->add('device', 'sw2', ['location' => $rack, 'type' => 'switch', 'item_group' => $stack], 'SW-CORE-U2', ['status' => 4]);
        $pp = $this->add('device', 'pp', ['location' => $rack, 'type' => 'patchpanel'], 'PP-A');
        $outlet = $this->add('device', 'outlet', ['location' => $office, 'type' => 'net_outlet'], '1.4/G.15');
        $ap = $this->add('device', 'ap', ['location' => $office, 'type' => 'accesspoint'], 'AP-Büro');
        $this->add('device', 'tpl', ['type' => 'switch', 'template' => true], 'Vorlage 24 Port');
        $this->add('device', 'foreign', ['location' => $this->ids['other_room'], 'type' => 'printer'], 'Drucker Lager');
        $this->add('device', 'odd', ['location' => $office, 'type' => 'kaffeemaschine'], 'Kaffee');

        $db->table('device_port_ip')->insert(['uuid' => $ipId = (string) Str::uuid(), 'ip' => '10.0.10.2/32', 'expected_ip' => '10.0.10.2', 'hostname' => 'sw-core', 'dhcp_address' => false]);
        $p2 = $this->add('device_port', 'sw_p2', ['device' => $sw1, 'type' => 10, 'speed' => 1000, 'expected_speed' => 1000, 'mac_address' => 'AA-BB-CC-00-00-02', 'poe' => true], 'GE0/0/2');
        $p10 = $this->add('device_port', 'sw_p10', ['device' => $sw1, 'type' => 11, 'speed' => 10000, 'device_port_ip' => $ipId], 'GE0/0/10');
        $this->add('device_port', 'sw_pwr', ['device' => $sw1, 'type' => 0], 'PSU1');
        $ppPort = $this->add('device_port', 'pp_p1', ['device' => $pp, 'type' => 10, 'coupling' => true], '1.4/G.15');
        $oPort = $this->add('device_port', 'outlet_p1', ['device' => $outlet, 'type' => 10], '1.4/G.15');
        $apPort = $this->add('device_port', 'ap_p1', ['device' => $ap, 'type' => 10], 'eth0');

        $range = $this->add('ip_range', 'range', ['ip_range' => '10.0.10.0/24', 'gateway' => '10.0.10.1/32', 'dns_server' => '10.0.10.53'], 'Clients');
        $vlan = $this->add('vlan', 'vlan', ['vlan' => '10', 'ip_range' => $range], 'Clients');
        $mgmt = $this->add('vlan', 'vlan_mgmt', ['vlan' => '99'], 'Management');
        $db->table('device_port_vlan')->insert([
            ['uuid' => (string) Str::uuid(), 'device_port' => $p2, 'vlan' => $vlan, 'expected_vlan' => $vlan, 'tagged' => false, 'expected_tagged' => false],
            ['uuid' => (string) Str::uuid(), 'device_port' => $p10, 'vlan' => $mgmt, 'expected_vlan' => null, 'tagged' => true, 'expected_tagged' => null],
        ]);

        $this->add('connection', 'c1', ['device_port_source' => $p2, 'device_port_destination' => $ppPort, 'expected_device_port_source' => $p2, 'expected_device_port_destination' => $ppPort,
            'type' => 'Cat 6a', 'length' => 2.5], 'K-0001');
        $this->add('connection', 'c2', ['device_port_source' => $ppPort, 'device_port_destination' => $oPort, 'type' => 'Cat 6a'], 'CLI: 1.4/G.15');
        $this->add('connection', 'c3', ['expected_device_port_source' => $oPort, 'expected_device_port_destination' => $apPort], 'nur Soll', ['status' => 6]);

        $this->add('journal', 'j1', ['reference_table' => 'connection', 'reference_uuid' => $this->ids['c2']], 'cli_record_link', ['description' => 'CLI room record by jdoe', 'users' => $this->ids['user']]);
        $this->add('device_lifecycle', 'l1', ['device' => $sw1, 'event_type' => 'warranty', 'value_date' => '2027-06-30'], 'Herstellergarantie');
        $this->add('device_lifecycle', 'l2', ['device' => $sw1, 'event_type' => 'audit', 'value_date' => '2026-01-15'], 'Prüfung');
    }

    public function test_dry_run_writes_nothing_and_reports(): void
    {
        $customer = Customer::factory()->create(['customer_number' => '10042']);
        $report = app(LegacyImporter::class)->run(['map' => ['Kunde Muster GmbH' => '10042']]);

        $this->assertFalse($report['committed']);
        $this->assertSame(6, $report['counts']['devices']['created']);       // 8 minus Vorlage und fremdes Gerät
        $this->assertSame(0, Device::query()->count());
        $this->assertSame(0, DB::table('legacy_import_map')->count());
        $this->assertSame(0, Site::query()->where('customer_id', $customer->id)->count());
        $this->assertTrue(collect($report['warnings'])->contains(fn ($w) => str_contains($w, 'Region „Unbekannte AG“')));
    }

    public function test_import_maps_everything_and_is_repeatable(): void
    {
        $customer = Customer::factory()->create(['customer_number' => '10042', 'name' => 'Muster GmbH']);
        Site::factory()->create(['customer_id' => $customer->id, 'name' => 'Hauptsitz', 'is_primary' => true]);
        User::factory()->create(['username' => 'jdoe']);

        $report = app(LegacyImporter::class)->run(['map' => ['Kunde Muster GmbH' => '10042'], 'commit' => true]);
        $this->assertTrue($report['committed']);

        // Orte: Komplex → Standort, Raum direkt unter der Region → Hauptstandort
        $campus = Site::query()->where('name', 'Campus Nord')->sole();
        $rack = Location::query()->where('name', 'Rack A')->sole();
        $this->assertSame([$campus->id, Location::RACK, 'Serverraum'], [$rack->site_id, $rack->type, $rack->parent->name]);
        $this->assertSame('Haus 1', $rack->parent->parent->name);
        $this->assertSame('Hauptsitz', Location::query()->where('name', 'Büro 1.04')->sole()->site->name);
        $this->assertSame(0, Location::query()->where('name', 'Lager')->count());

        // Geräte: Typen, Stack, HE, Status, Vorlage übersprungen
        $sw1 = Device::query()->where('name', 'SW-CORE-U1')->sole();
        $sw2 = Device::query()->where('name', 'SW-CORE-U2')->sole();
        $this->assertSame([1, 40, 'Huawei', 'import', $campus->id], [$sw1->stack_unit, $sw1->rack_position, $sw1->manufacturer, $sw1->source, $sw1->site_id]);
        $this->assertSame([$sw1->stack_group, 2, 'offline'], [$sw2->stack_group, $sw2->stack_unit, $sw2->status]);
        $this->assertSame('access_point', Device::query()->where('name', 'AP-Büro')->value('type'));
        $this->assertSame('other', Device::query()->where('name', 'Kaffee')->value('type'));
        $this->assertSame(0, Device::query()->where('name', 'Vorlage 24 Port')->count());

        // Ports: Typ, natürliche Reihenfolge, MAC, IP aus device_port_ip
        $ports = DevicePort::query()->where('device_id', $sw1->id)->orderBy('sort')->get();
        $this->assertSame(['GE0/0/2', 'GE0/0/10', 'PSU1'], $ports->pluck('name')->all());
        $this->assertSame(['rj45', 'sfp', 'c14'], $ports->pluck('type')->all());
        $this->assertSame(['AA:BB:CC:00:00:02', true], [$ports[0]->mac_address, $ports[0]->poe]);
        $this->assertSame(['10.0.10.2', '10.0.10.2', 'sw-core', 10000], [$ports[1]->ip, $ports[1]->expected_ip, $ports[1]->hostname, $ports[1]->speed]);
        $this->assertTrue(DevicePort::query()->where('name', '1.4/G.15')->whereHas('device', fn ($q) => $q->where('type', 'patchpanel'))->value('coupling'));

        // VLANs (Kunde über die nutzenden Ports), IP-Bereich mit VLAN, Port-VLANs Ist/Soll
        $vlan = Vlan::query()->where('vid', 10)->sole();
        $this->assertSame($customer->id, $vlan->customer_id);
        $range = IpRange::query()->sole();
        $this->assertSame(['10.0.10.0/24', '10.0.10.1', $vlan->id], [$range->cidr, $range->gateway, $range->vlan_id]);
        $this->assertSame(2, DB::table('device_port_vlans')->where('device_port_id', $ports[0]->id)->where('vlan', 10)->count());
        $this->assertTrue((bool) DB::table('device_port_vlans')->where('device_port_id', $ports[1]->id)->where('vlan', 99)->value('tagged'));

        // Verbindungen: Ist und Soll, nur Soll, Status
        $c1 = Connection::query()->where('cable_name', 'K-0001')->sole();
        $this->assertSame([$ports[0]->id, $ports[0]->id, 2.5, 'Cat 6a'], [$c1->port_a_id, $c1->expected_port_a_id, (float) $c1->length_m, $c1->cable_type]);
        $soll = Connection::query()->where('cable_name', 'nur Soll')->sole();
        $this->assertSame([null, 'unused'], [$soll->port_a_id, $soll->status]);
        $this->assertNotNull($soll->expected_port_a_id);

        // Journal mit Benutzer und Datum, Lifecycle
        $j = JournalEntry::query()->where('source', 'import')->sole();
        $this->assertSame(['Connection', 'jdoe', '2025-03-01'], [$j->subject_type, User::find($j->user_id)?->username, $j->created_at->toDateString()]);
        $events = LifecycleEvent::query()->where('device_id', $sw1->id)->orderBy('date')->get();
        $this->assertSame(['other', 'warranty_end'], $events->pluck('event')->all());
        $this->assertStringContainsString('DEV: audit', $events[0]->note);

        // 3D-Lage bleibt in der Zuordnung erhalten
        $this->assertSame(['x' => 1, 'y' => 0, 'z' => 2], json_decode(DB::table('legacy_import_map')->where('source_id', $this->ids['rack'])->value('data'), true)['position']);

        // Zweiter Lauf: nichts doppelt, Änderungen in DEV werden übernommen
        DB::connection('legacy')->table('device')->where('uuid', $this->ids['sw1'])->update(['serial' => 'SN1-NEU']);
        $again = app(LegacyImporter::class)->run(['map' => ['Kunde Muster GmbH' => '10042'], 'commit' => true]);
        $this->assertSame(0, $again['counts']['devices']['created']);
        $this->assertSame(6, Device::query()->count());
        $this->assertSame(3, Connection::query()->count());
        $this->assertSame(1, JournalEntry::query()->where('source', 'import')->count());
        $this->assertSame('SN1-NEU', $sw1->refresh()->serial);
    }

    public function test_fallback_customer_and_command(): void
    {
        Customer::factory()->create(['customer_number' => '10042']);
        $this->artisan('portflow:import-legacy', ['--customer' => '10042', '--map' => ['kaputt']])->assertFailed();
        $this->artisan('portflow:import-legacy', ['--customer' => '10042', '--include-templates' => true, '--commit' => true])
            ->expectsOutputToContain('Übernommen')->assertSuccessful();

        // --customer gilt für alle Regionen ohne eigene Zuordnung und für Geräte ohne Ort
        $this->assertSame(1, Location::query()->where('name', 'Lager')->count());
        $this->assertSame(1, Device::query()->where('name', 'Vorlage 24 Port')->count());
        $this->assertSame(8, Device::query()->count());
    }
}
