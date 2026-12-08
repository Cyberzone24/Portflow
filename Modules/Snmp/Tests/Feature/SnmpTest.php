<?php

namespace Modules\Snmp\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Modules\Customers\Models\Customer;
use Modules\Network\Events\NetworkObserved;
use Modules\Network\Models\Connection;
use Modules\Network\Models\Device;
use Modules\Network\Models\DevicePortNeighbor;
use Modules\Network\Models\DevicePortNode;
use Modules\Network\Models\JournalEntry;
use Modules\Network\Tests\NetworkFixtures;
use Modules\Sensors\Models\Sensor;
use Modules\Sensors\Models\SensorJob;
use Modules\Snmp\Models\SnmpTarget;
use Modules\Snmp\Services\SnmpOids;
use Modules\Snmp\Services\SnmpParser;
use Modules\Snmp\Services\SnmpSync;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class SnmpTest extends TestCase
{
    use NetworkFixtures, RefreshDatabase;

    private Device $master;

    private Device $member;

    protected function setUp(): void
    {
        parent::setUp();
        config(['sensors.poll_wait_seconds' => 0]);
        $this->buildNetwork(Customer::factory()->create());
        $this->master = Device::factory()->in($this->rack)->type('switch')->create(['name' => 'SW-STACK', 'mgmt_ip' => '10.0.0.2', 'stack_group' => 'stk1', 'stack_unit' => 1]);
        $this->member = Device::factory()->in($this->rack)->type('switch')->create(['name' => 'SW-STACK-2', 'stack_group' => 'stk1', 'stack_unit' => 2]);
    }

    // ---------------------------------------------------------------- Testdaten

    private static function s(string $text): array
    {
        return ['x', bin2hex($text)];
    }

    private static function mac(string $mac): string
    {
        return implode('.', array_map('hexdec', explode(':', $mac)));
    }

    /** Rohdaten wie vom Sensor: Huawei-Stack, Mitglied 0 und 1 (ab 0 gezählt), dazu ein nicht dokumentiertes Mitglied 2 */
    private function walks(array $override = []): array
    {
        $ifs = [
            1 => ['InLoopBack0', 24, 1, null, null],
            2 => ['NULL0', 1, 1, null, null],
            3 => ['MEth0/0/1', 6, 1, 100, '0c:00:00:00:00:03'],
            5 => ['GigabitEthernet0/0/1', 6, 1, 1000, '0c:00:00:00:00:05'],
            6 => ['GigabitEthernet0/0/2', 6, 2, 0, '0c:00:00:00:00:06'],
            7 => ['XGigabitEthernet0/0/3', 6, 1, 10000, '0c:00:00:00:00:07'],
            8 => ['GigabitEthernet1/0/1', 6, 1, 1000, '0c:00:00:00:00:08'],
            9 => ['GigabitEthernet2/0/1', 6, 1, 1000, '0c:00:00:00:00:09'],
            50 => ['Vlanif10', 136, 1, 0, '0c:00:00:00:00:32'],
        ];
        $rows = fn (callable $fn) => array_map(fn ($i) => [(string) $i, ...$fn($ifs[$i], $i)], array_keys($ifs));
        $octets = $override['octets'] ?? [];

        $walks = [
            'system' => [['1.0', ...self::s("Huawei Versatile Routing Platform Software\r\nVRP (R) software")], ['2.0', 'o', '1.3.6.1.4.1.2011.2.23.533'],
                ['3.0', 'i', 123456], ['5.0', ...self::s('SW-STACK')]],
            'ifName' => $rows(fn ($f) => self::s($f[0])),
            'ifDescr' => $rows(fn ($f) => self::s($f[0])),
            'ifType' => $rows(fn ($f) => ['i', $f[1]]),
            'ifOperStatus' => $rows(fn ($f) => ['i', $f[2]]),
            'ifAdminStatus' => $rows(fn () => ['i', 1]),
            'ifHighSpeed' => $rows(fn ($f) => ['i', (int) $f[3]]),
            'ifPhysAddress' => $rows(fn ($f) => ['x', $f[4] ? str_replace(':', '', $f[4]) : '']),
            'ifHCInOctets' => $rows(fn ($f, $i) => ['i', $octets[$i] ?? 1000 * $i]),
            'ifHCOutOctets' => $rows(fn () => ['i', 0]),
            'ifAlias' => [['5', ...self::s('Büro 1.04')]],
            'ipAdEntIfIndex' => [['10.0.10.1', 'i', 50], ['10.0.0.2', 'i', 3]],
            'basePortIfIndex' => [['1', 'i', 5], ['2', 'i', 6], ['3', 'i', 7], ['4', 'i', 8], ['5', 'i', 9]],
            'pvid' => [['1', 'i', 10], ['2', 'i', 1], ['3', 'i', 1], ['4', 'i', 20], ['5', 'i', 1]],
            // Bitmaps: Bit 7 von Byte 0 = Bridge-Port 1
            'vlanEgress' => [['0.1', 'x', '68'], ['0.10', 'x', 'a0'], ['0.20', 'x', '30']],
            'vlanUntagged' => [['0.1', 'x', '68'], ['0.10', 'x', '80'], ['0.20', 'x', '10']],
            'vlanName' => [['10', ...self::s('Clients')], ['20', ...self::s('Voice')]],
            'qFdbPort' => [['10.'.self::mac('00:11:22:33:44:55'), 'i', 1], ['20.'.self::mac('00:11:22:33:44:66'), 'i', 4], ['10.'.self::mac('0c:00:00:00:00:05'), 'i', 1]],
            'qFdbStatus' => [['10.'.self::mac('00:11:22:33:44:55'), 'i', 3], ['20.'.self::mac('00:11:22:33:44:66'), 'i', 3], ['10.'.self::mac('0c:00:00:00:00:05'), 'i', 4]],
            'ipNetToMedia' => [['50.10.0.10.55', 'x', '001122334455']],
            'ipNetToPhysical' => [['50.2.16.32.1.13.184.0.0.0.0.0.0.0.0.0.0.0.102', 'x', '001122334466']],
            'lldpLocPortIdSubtype' => [['3', 'i', 5]],
            'lldpLocPortId' => [['3', ...self::s('XGigabitEthernet0/0/3')]],
            'lldpRemChassisIdSubtype' => [['0.3.1', 'i', 4]],
            'lldpRemChassisId' => [['0.3.1', 'x', 'aabbcc000001']],
            'lldpRemPortIdSubtype' => [['0.3.1', 'i', 5]],
            'lldpRemPortId' => [['0.3.1', ...self::s('Port 8')]],
            'lldpRemSysName' => [['0.3.1', ...self::s('SW-CORE-01')]],
            'lldpRemManAddr' => [['0.3.1.1.4.10.0.0.1', 'i', 2]],
            'pethDetection' => [['1.1', 'i', 3], ['1.2', 'i', 2], ['2.1', 'i', 1]],
            'entClass' => [['1', 'i', 3], ['2', 'i', 3], ['100', 'i', 10]],
            'entModel' => [['1', ...self::s('S5735-L24P4X')], ['2', ...self::s('S5735-L24P4X')]],
            'entSerial' => [['1', ...self::s('2102A')], ['2', ...self::s('2102B')]],
            'entSoftwareRev' => [['1', ...self::s($override['firmware'] ?? 'V200R021C10')], ['2', ...self::s($override['firmware'] ?? 'V200R021C10')]],
        ];

        return array_merge($walks, $override['walks'] ?? []);
    }

    /** Sensor anlegen und einschreiben → Token */
    private function sensorToken(array $capabilities = ['discovery', 'snmp']): string
    {
        $res = $this->actingAs($this->technician())->postJson("/api/v1/customers/{$this->customer->id}/sensors", ['name' => 'Sensor', 'site_id' => $this->site->id])->assertCreated();
        $token = $this->postJson('/api/sensor/v1/enroll', ['token' => $res->json('data.enrollment_token'), 'capabilities' => $capabilities])->assertCreated()->json('data.token');
        app('auth')->forgetGuards();

        return $token;
    }

    private function target(array $attrs = []): SnmpTarget
    {
        return SnmpTarget::create($attrs + ['customer_id' => $this->customer->id, 'device_id' => $this->master->id, 'version' => '2c', 'community' => 'geheim-123']);
    }

    /** Job einreihen, als Sensor abholen und Ergebnis liefern */
    private function pollViaSensor(SnmpTarget $target, string $token, array $result, string $status = 'done', ?string $error = null): array
    {
        $this->actingAs($this->technician())->postJson("/api/v1/snmp-targets/{$target->id}/poll")->assertStatus(202);
        app('auth')->forgetGuards();
        $job = $this->withHeaders(['Authorization' => "Bearer {$token}"])->getJson('/api/sensor/v1/jobs/next?wait=0')->assertOk()->json('data');
        $this->withHeaders(['Authorization' => "Bearer {$token}"])->postJson("/api/sensor/v1/jobs/{$job['id']}/result", ['status' => $status, 'result' => $result, 'error' => $error])->assertOk();

        return $job;
    }

    // ---------------------------------------------------------------- Parser

    public function test_parser_classifies_interfaces_and_decodes_tables(): void
    {
        $snap = (new SnmpParser)->parse($this->walks());

        $this->assertSame(['system', 'system', 'mgmt', 'physical', 'physical', 'physical', 'physical', 'physical', 'virtual'], array_column($snap['interfaces'], 'class'));
        $this->assertSame([0, 0, 0, 1, 2], array_values(array_filter(array_column($snap['interfaces'], 'unit', 'index'), fn ($u, $i) => $i >= 5 && $i <= 9, ARRAY_FILTER_USE_BOTH)));
        $this->assertSame(['10.0.10.1'], $snap['interfaces'][50]['ips']);
        $this->assertSame('Büro 1.04', $snap['interfaces'][5]['alias']);
        $this->assertSame("Huawei Versatile Routing Platform Software\r\nVRP (R) software", $snap['system']['descr']);

        $this->assertSame(['native' => 10, 'tagged' => []], $snap['vlans'][5]);
        $this->assertSame(['native' => 1, 'tagged' => [10, 20]], $snap['vlans'][7]);
        $this->assertSame(['native' => 20, 'tagged' => []], $snap['vlans'][8]);
        $this->assertSame([10 => 'Clients', 20 => 'Voice'], $snap['vlan_names']);

        // FDB ohne eigene MAC (Status 4), ARP aus IPv4- und IPv6-Tabelle
        $this->assertSame([['mac' => '00:11:22:33:44:55', 'vlan' => 10, 'if_index' => 5], ['mac' => '00:11:22:33:44:66', 'vlan' => 20, 'if_index' => 8]], $snap['fdb']);
        $this->assertSame(['10.0.10.55' => '00:11:22:33:44:55', '2001:db8::66' => '00:11:22:33:44:66'], $snap['arp']);

        $this->assertSame([['if_index' => 7, 'chassis_id' => 'AA:BB:CC:00:00:01', 'port_id' => 'Port 8', 'port_desc' => null, 'sys_name' => 'SW-CORE-01', 'mgmt_ip' => '10.0.0.1']], $snap['neighbors']);
        $this->assertSame([5 => 'delivering', 6 => 'searching', 8 => 'disabled'], $snap['poe']);
        $this->assertSame(['2102A', '2102B'], array_column($snap['chassis'], 'serial'));
        $this->assertSame([1, 9, 10, 19, 20, 21, 22, 23], SnmpParser::portList('80c03e'));
    }

    public function test_port_name_keys(): void
    {
        $this->assertSame(SnmpSync::key('GE0/0/1'), SnmpSync::key('GigabitEthernet0/0/1'));
        $this->assertSame(SnmpSync::key('Gi1/0/01'), SnmpSync::key('GigabitEthernet1/0/1'));
        $this->assertSame(SnmpSync::key('XGE0/0/3'), SnmpSync::key('TenGigabitEthernet0/0/3'));
        $this->assertSame(SnmpSync::key('Port 5'), SnmpSync::key('5'));
        $this->assertNotSame(SnmpSync::key('GE0/0/1'), SnmpSync::key('XGE0/0/1'));
    }

    // ---------------------------------------------------------------- Ablauf über den Sensor

    public function test_poll_via_sensor_documents_stack(): void
    {
        Event::fake([NetworkObserved::class]);
        $token = $this->sensorToken();
        $target = $this->target();

        // Abholung: Zugangsdaten nur in der Antwort an den Sensor, nie im Job
        $this->actingAs($this->technician())->postJson("/api/v1/snmp-targets/{$target->id}/poll")->assertStatus(202);
        $this->actingAs($this->technician())->postJson("/api/v1/snmp-targets/{$target->id}/poll")->assertStatus(202); // offener Job: kein zweiter
        $this->assertSame(1, SensorJob::query()->where('type', 'snmp')->count());
        app('auth')->forgetGuards();
        $job = $this->withHeaders(['Authorization' => "Bearer {$token}"])->getJson('/api/sensor/v1/jobs/next?wait=0')->assertOk()->json('data');
        $this->assertSame(['snmp', '10.0.0.2', '2c', ['community' => 'geheim-123']], [$job['type'], $job['params']['host'], $job['params']['version'], $job['params']['credentials']]);
        $this->assertArrayHasKey('lldpRemChassisId', $job['params']['walks']);
        $this->assertStringNotContainsString('geheim-123', json_encode(SensorJob::findOrFail($job['id'])->getAttributes()));
        $this->assertStringNotContainsString('geheim-123', (string) \DB::table('snmp_targets')->value('community'));

        $this->withHeaders(['Authorization' => "Bearer {$token}"])->postJson("/api/sensor/v1/jobs/{$job['id']}/result", [
            'status' => 'done', 'result' => ['walks' => $this->walks(), 'scanner' => 'net-snmp 5.9.4', 'duration_ms' => 1200],
        ])->assertOk()->assertJsonPath('data.status', 'done')->assertJsonPath('data.result.ports_created', 5);
        Event::assertDispatched(NetworkObserved::class, fn ($e) => $e->source === 'snmp');

        // Ports je Stack-Mitglied, Typen aus Name und Klasse
        $this->assertSame(['GigabitEthernet0/0/1' => 'rj45', 'GigabitEthernet0/0/2' => 'rj45', 'MEth0/0/1' => 'mgmt', 'XGigabitEthernet0/0/3' => 'sfp'],
            $this->master->ports()->get()->sortBy('name')->pluck('type', 'name')->all());
        $this->assertSame(['GigabitEthernet1/0/1'], $this->member->ports()->pluck('name')->all());

        $ge1 = $this->port($this->master, 'GigabitEthernet0/0/1');
        $this->assertSame(['up', 1000, 'delivering', '0C:00:00:00:00:05', 'snmp:5', true], [$ge1->oper_status, $ge1->speed, $ge1->poe_status, $ge1->mac_address, $ge1->external_id, $ge1->poe]);
        $this->assertNotNull($ge1->last_active_on);
        $ge2 = $this->port($this->master, 'GigabitEthernet0/0/2');
        $this->assertSame(['down', null, 'searching'], [$ge2->oper_status, $ge2->speed, $ge2->poe_status]);
        $this->assertSame('10.0.0.2', $this->port($this->master, 'MEth0/0/1')->ip);

        // VLANs: Ist und, bei neuen Ports, als Soll übernommen
        $vlans = fn ($port, $expected) => $port->vlans()->where('is_expected', $expected)->orderBy('vlan')->get()->map(fn ($v) => $v->vlan.($v->tagged ? 't' : 'u'))->all();
        $xge = $this->port($this->master, 'XGigabitEthernet0/0/3');
        $this->assertSame(['1u', '10t', '20t'], $vlans($xge, false));
        $this->assertSame(['1u', '10t', '20t'], $vlans($xge, true));
        $this->assertSame(['10u'], $vlans($ge1, false));

        // LLDP-Nachbar am Uplink, Clients mit IP aus ARP (auch IPv6), keine eigene MAC
        $neighbor = DevicePortNeighbor::query()->sole();
        $this->assertSame([$xge->id, 'AA:BB:CC:00:00:01', 'Port 8', 'SW-CORE-01', '10.0.0.1', 'snmp'],
            [$neighbor->device_port_id, $neighbor->remote_chassis_id, $neighbor->remote_port_id, $neighbor->remote_sys_name, $neighbor->remote_mgmt_ip, $neighbor->source]);
        $nodes = DevicePortNode::query()->orderBy('mac_address')->get();
        $this->assertSame([['00:11:22:33:44:55', '10.0.10.55', 10, $ge1->id], ['00:11:22:33:44:66', '2001:db8::66', 20, $this->port($this->member, 'GigabitEthernet1/0/1')->id]],
            $nodes->map(fn ($n) => [$n->mac_address, $n->ip, $n->vlan, $n->device_port_id])->all());

        // Geräte: Hersteller aus sysObjectID, Modell/Seriennummer je Chassis, Firmware
        $this->master->refresh();
        $this->member->refresh();
        $this->assertSame(['Huawei', 'S5735-L24P4X', '2102A', 'V200R021C10'], [$this->master->manufacturer, $this->master->model, $this->master->serial, $this->master->firmware]);
        $this->assertSame('2102B', $this->member->serial);
        $this->assertNotNull($this->member->last_observed_at);

        // Nicht dokumentiertes Stack-Mitglied 3 → Warnung, Interface im Bericht
        $target->refresh();
        $this->assertSame('partial', $target->last_status);
        $this->assertStringContainsString('Stack-Mitglied 3', $target->last_error);
        $unknown = collect($target->snapshot['interfaces'])->whereNull('port_id')->pluck('class', 'name')->all();
        $this->assertSame(['InLoopBack0' => 'system', 'NULL0' => 'system', 'GigabitEthernet2/0/1' => 'physical', 'Vlanif10' => 'virtual'], $unknown);
        $this->assertSame(1, $target->last_stats['unknown_interfaces']);
        $this->assertSame([5 => 5000, 6 => 6000], array_intersect_key($target->counters, [5 => 1, 6 => 1]));

        // Ausgabe für Benutzer ohne Geheimnisse
        $res = $this->actingAs($this->technician())->getJson("/api/v1/customers/{$this->customer->id}/snmp-targets")->assertOk()
            ->assertJsonPath('data.0.has_community', true)->assertJsonPath('data.0.last_status', 'partial')->assertJsonPath('data.0.system.name', 'SW-STACK');
        $this->assertStringNotContainsString('geheim-123', $res->getContent());

        // SNMP-Jobs erscheinen nicht in der Scan-Liste
        $this->getJson("/api/v1/customers/{$this->customer->id}/scans")->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_second_poll_updates_activity_firmware_and_reports_new_interfaces(): void
    {
        $token = $this->sensorToken();
        $target = $this->target();
        $this->pollViaSensor($target, $token, ['walks' => $this->walks()]);
        $ge2 = $this->port($this->master, 'GigabitEthernet0/0/2');
        $ge2->update(['last_active_on' => null, 'description' => 'von Hand']);

        // Port unten, aber Zähler verändert → heute aktiv; neues physisches Interface wird nicht angelegt
        $walks = $this->walks(['octets' => [6 => 9999], 'firmware' => 'V200R022C00']);
        $walks['ifName'][] = ['10', ...self::s('GigabitEthernet0/0/4')];
        $walks['ifType'][] = ['10', 'i', 6];
        $this->pollViaSensor($target, $token, ['walks' => $walks]);

        $ge2->refresh();
        $this->assertSame([now()->toDateString(), 'von Hand'], [$ge2->last_active_on?->toDateString() ?? (string) $ge2->last_active_on, $ge2->description]);
        $this->assertSame(4, $this->master->ports()->count());
        $target->refresh();
        $this->assertContains('GigabitEthernet0/0/4', collect($target->snapshot['interfaces'])->whereNull('port_id')->pluck('name')->all());
        $this->assertSame('V200R022C00', $this->master->refresh()->firmware);
        $this->assertTrue(JournalEntry::query()->where('action', 'firmware_changed')->where('message', 'like', '%V200R021C10 → V200R022C00%')->exists());

        // Port-Abgleich über Kurzform: von Hand „GE0/0/9“ dokumentiert, Interface „GigabitEthernet0/0/9“
        $manual = $this->master->ports()->create(['name' => 'GE0/0/9']);
        $walks['ifName'][] = ['11', ...self::s('GigabitEthernet0/0/9')];
        $walks['ifType'][] = ['11', 'i', 6];
        $walks['ifOperStatus'][] = ['11', 'i', 1];
        $this->pollViaSensor($target, $token, ['walks' => $walks]);
        $this->assertSame(['up', 'GigabitEthernet0/0/9', 'snmp:11'], [$manual->refresh()->oper_status, $manual->observed_name, $manual->external_id]);
    }

    public function test_failures_are_journaled_once_and_recovery_is_noted(): void
    {
        $token = $this->sensorToken();
        $target = $this->target();
        $this->pollViaSensor($target, $token, [], 'failed', 'Keine Antwort von 10.0.0.2:161');
        $this->pollViaSensor($target, $token, [], 'failed', 'Keine Antwort von 10.0.0.2:161');
        $this->assertSame(['failed', 'Keine Antwort von 10.0.0.2:161'], [$target->refresh()->last_status, $target->last_error]);
        $this->assertSame(1, JournalEntry::query()->where('action', 'snmp_failed')->count());

        // Antwort ohne Interfaces gilt als Fehler
        $this->pollViaSensor($target, $token, ['walks' => ['system' => []], 'errors' => ['ifName' => 'Zeitüberschreitung']]);
        $this->assertSame('failed', $target->refresh()->last_status);
        $this->assertStringContainsString('Keine Interfaces', $target->last_error);

        $this->pollViaSensor($target, $token, ['walks' => $this->walks()]);
        $this->assertSame(1, JournalEntry::query()->where('action', 'snmp_recovered')->count());
        $this->assertSame(0, Device::query()->where('id', $this->switch->id)->whereNotNull('last_observed_at')->count());
    }

    public function test_sensor_selection_and_scheduler(): void
    {
        $target = $this->target(['interval_minutes' => 30]);

        // Kein Sensor bzw. Sensor ohne SNMP → Fehler
        $this->actingAs($this->technician())->postJson("/api/v1/snmp-targets/{$target->id}/poll")->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'Kein Sensor'));
        $this->sensorToken(['discovery']);
        $this->actingAs($this->technician())->postJson("/api/v1/snmp-targets/{$target->id}/poll")->assertStatus(422);

        $token = $this->sensorToken(['discovery', 'snmp']);
        $snmpSensor = Sensor::query()->get()->first(fn ($s) => in_array('snmp', $s->capabilities, true));
        $this->artisan('snmp:poll', ['--due' => true])->assertSuccessful();
        $this->assertSame($snmpSensor->id, SensorJob::query()->where('type', 'snmp')->sole()->sensor_id);

        // Offener Job sperrt; nach Abschluss erst wieder nach dem Intervall fällig
        $this->artisan('snmp:poll', ['--due' => true])->assertSuccessful();
        $this->assertSame(1, SensorJob::query()->where('type', 'snmp')->count());
        $job = $this->withHeaders(['Authorization' => "Bearer {$token}"])->getJson('/api/sensor/v1/jobs/next?wait=0')->json('data');
        $this->withHeaders(['Authorization' => "Bearer {$token}"])->postJson("/api/sensor/v1/jobs/{$job['id']}/result", ['status' => 'done', 'result' => ['walks' => $this->walks()]])->assertOk();
        $this->artisan('snmp:poll', ['--due' => true]);
        $this->assertSame(1, SensorJob::query()->where('type', 'snmp')->count());
        $this->travel(31)->minutes();
        $this->artisan('snmp:poll', ['--due' => true]);
        $this->assertSame(2, SensorJob::query()->where('type', 'snmp')->count());
    }

    public function test_reports(): void
    {
        $token = $this->sensorToken();
        $target = $this->target();
        $this->pollViaSensor($target, $token, ['walks' => $this->walks()]);
        $this->actingAs($this->technician());
        $base = "/api/v1/customers/{$this->customer->id}/reports";

        // Ungenutzte Ports: nur beobachtete Ports von Infrastrukturgeräten; nie aktiv oder zu lange her
        $ge2 = $this->port($this->master, 'GigabitEthernet0/0/2');
        $this->assertSame(['GigabitEthernet0/0/2'], collect($this->getJson("{$base}/stale-ports")->assertOk()->json('data'))->pluck('name')->all());
        $this->port($this->master, 'GigabitEthernet0/0/1')->update(['last_active_on' => now()->subDays(40)]);
        Connection::factory()->between($ge2, $this->port($this->patchpanel, '1.4/G.13'))->create();
        $stale = collect($this->getJson("{$base}/stale-ports?days=30")->json('data'))->keyBy('name');
        $this->assertSame(['GigabitEthernet0/0/1', 'GigabitEthernet0/0/2'], $stale->keys()->sort()->values()->all());
        $this->assertSame([40, true, null], [$stale['GigabitEthernet0/0/1']['idle_days'], $stale['GigabitEthernet0/0/2']['connected'], $stale['GigabitEthernet0/0/2']['idle_days']]);

        // Clients: Suche nach MAC-Teil, IP, VLAN
        $this->assertSame(['00:11:22:33:44:55'], collect($this->getJson("{$base}/clients?q=44:55")->json('data'))->pluck('mac_address')->all());
        $this->assertSame(['00:11:22:33:44:55'], collect($this->getJson("{$base}/clients?q=10.0.10")->json('data'))->pluck('mac_address')->all());
        $this->getJson("{$base}/clients?q=20")->assertJsonPath('data.0.ip', '2001:db8::66')->assertJsonPath('data.0.device.name', 'SW-STACK-2');
        $this->getJson("{$base}/clients")->assertJsonPath('meta.total', 2);

        // Topologie: Gegenüber über die Chassis-MAC aufgelöst, Abgleich mit der Kabelverfolgung
        $xge = $this->port($this->master, 'XGigabitEthernet0/0/3');
        $row = fn () => $this->getJson("{$base}/topology")->assertOk()->json('data.0');
        $this->assertSame(['undocumented', 'SW-CORE-01', 'Port 8'], [$row()['state'], $row()['remote']['device']['name'], $row()['remote']['port']['name']]);
        $cable = Connection::factory()->between($xge, $this->port($this->switch, 'Port 8'))->create();
        $this->assertSame('documented', $row()['state']);
        $cable->update(['port_b_id' => $this->port($this->switch, 'Port 7')->id]);
        $this->assertSame('mismatch', $row()['state']);

        // Unbekannte Interfaces je Klasse
        $res = $this->getJson("{$base}/unknown-interfaces")->assertOk();
        $this->assertSame(['physical' => 1, 'virtual' => 1, 'system' => 2], $res->json('counts'));
        $this->assertSame('GigabitEthernet2/0/1', $res->json('data.0.name'));
        $this->assertSame(['Vlanif10'], collect($this->getJson("{$base}/unknown-interfaces?class=virtual")->json('data'))->pluck('name')->all());

        // Lauf-Historie mit SNMP
        $this->getJson("{$base}/runs")->assertOk()->assertJsonPath('data.0.type', 'snmp')->assertJsonPath('data.0.type_label', 'SNMP-Abfrage')
            ->assertJsonPath('data.0.result.ports_created', 5);
        $this->getJson("{$base}/runs?type=discovery")->assertJsonCount(0, 'data');

        // Fremder Kunde
        $this->actingAs($this->reader())->getJson("{$base}/topology")->assertForbidden();
    }

    public function test_target_api_validates_and_keeps_secrets(): void
    {
        $admin = $this->admin();
        $url = "/api/v1/customers/{$this->customer->id}/snmp-targets";

        $this->actingAs($this->technician())->postJson($url, ['device_id' => $this->master->id, 'version' => '2c', 'community' => 'x'])->assertForbidden();
        $this->actingAs($admin)->postJson($url, ['device_id' => $this->master->id, 'version' => '2c'])->assertUnprocessable()->assertJsonValidationErrors('community');
        $this->actingAs($admin)->postJson($url, ['device_id' => $this->member->id, 'version' => '2c', 'community' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('host');
        $foreign = Device::factory()->create();
        $this->actingAs($admin)->postJson($url, ['device_id' => $foreign->id, 'version' => '2c', 'community' => 'x', 'host' => '10.0.0.9'])->assertUnprocessable()->assertJsonValidationErrors('device_id');
        $this->actingAs($admin)->postJson($url, ['device_id' => $this->master->id, 'version' => '3', 'username' => 'mon', 'priv_password' => 'priv-pass-1'])->assertUnprocessable();

        $id = $this->actingAs($admin)->postJson($url, [
            'device_id' => $this->master->id, 'version' => '3', 'username' => 'monitor', 'auth_protocol' => 'SHA-256', 'auth_password' => 'auth-pass-1',
            'priv_protocol' => 'AES', 'priv_password' => 'priv-pass-1', 'modules' => ['vlans', 'lldp'], 'interval_minutes' => 15,
        ])->assertCreated()->assertJsonPath('data.security_level', 'authPriv')->assertJsonPath('data.has_priv_password', true)->json('data.id');
        $this->actingAs($admin)->postJson($url, ['device_id' => $this->master->id, 'version' => '2c', 'community' => 'x'])->assertJsonValidationErrors('device_id');

        // Leere Passwörter behalten den gespeicherten Wert
        $this->actingAs($admin)->patchJson("/api/v1/snmp-targets/{$id}", ['auth_password' => '', 'priv_password' => null, 'enabled' => false])->assertOk()
            ->assertJsonPath('data.security_level', 'authPriv')->assertJsonPath('data.enabled', false);
        $target = SnmpTarget::findOrFail($id);
        $this->assertSame(['username' => 'monitor', 'auth_protocol' => 'SHA-256', 'auth_password' => 'auth-pass-1', 'priv_protocol' => 'AES', 'priv_password' => 'priv-pass-1'], $target->credentials());
        $this->assertSame(['system', 'pvid', 'lldpRemSysName'], array_values(array_intersect(['system', 'pvid', 'lldpRemSysName', 'qFdbPort', 'entSerial'], array_keys(SnmpOids::walks($target->modules)))));
        $this->assertStringNotContainsString('auth-pass-1', json_encode(Activity::query()->get()->toArray()));

        $this->actingAs($admin)->deleteJson("/api/v1/snmp-targets/{$id}")->assertNoContent();
        $this->assertSame(0, SnmpTarget::count());
    }
}
