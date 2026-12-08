<?php

namespace Modules\Unifi\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Modules\Cybertools\Models\CybertoolsDevice;
use Modules\Network\Models\Device;
use Modules\Network\Models\DevicePortNeighbor;
use Modules\Network\Models\DevicePortNode;
use Modules\Network\Models\IpRange;
use Modules\Network\Models\JournalEntry;
use Modules\Network\Models\Vlan;
use Modules\Network\Models\Wlan;
use Modules\Network\Tests\NetworkFixtures;
use Modules\Unifi\Models\UnifiConsole;
use Modules\Unifi\Services\UnifiMapper;
use Modules\Unifi\Services\UnifiSync;
use Tests\TestCase;

class UnifiSyncTest extends TestCase
{
    use NetworkFixtures, RefreshDatabase;

    private const BASE = 'https://192.168.1.1/proxy/network';

    private UnifiConsole $console;

    /** Antwort von stat/device, im Test veränderbar */
    private array $devices;

    /** Antwort von rest/wlanconf, im Test veränderbar */
    private array $wlans = [
        ['_id' => 'w-office', 'name' => 'Firma', 'security' => 'wpapsk', 'wpa_mode' => 'wpa2', 'wpa_enc' => 'ccmp', 'networkconf_id' => 'n-office', 'enabled' => true],
        ['_id' => 'w-guest', 'name' => 'Gast', 'security' => 'open', 'is_guest' => true, 'l2_isolation' => false, 'networkconf_id' => 'n-guest', 'enabled' => true],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildNetwork();
        $this->console = UnifiConsole::create([
            'customer_id' => $this->customer->id, 'site_id' => $this->site->id, 'name' => 'UDM Zentrale',
            'mode' => 'local', 'base_url' => 'https://192.168.1.1', 'api_key' => 'k', 'verify_tls' => false,
        ]);
        $this->devices = [
            [
                'mac' => 'aa:bb:cc:00:00:01', 'type' => 'usw', 'model' => 'USW24P', 'name' => 'Switch Keller', 'serial' => 'SN1',
                'version' => '7.1.66', 'ip' => '10.0.0.2', 'state' => 1,
                'port_table' => [
                    ['port_idx' => 1, 'name' => 'Port 1', 'up' => true, 'enable' => true, 'speed' => 1000, 'media' => 'GE', 'port_poe' => true, 'poe_power' => '3.20', 'portconf_id' => 'pc-office'],
                    ['port_idx' => 2, 'name' => 'Uplink', 'up' => true, 'enable' => true, 'speed' => 10000, 'media' => 'SFP+', 'portconf_id' => 'pc-all'],
                    ['port_idx' => 3, 'name' => 'Port 3', 'up' => false, 'enable' => false, 'speed' => 0, 'native_networkconf_id' => 'n-guest', 'tagged_vlan_mgmt' => 'block_all'],
                    ['port_idx' => 9, 'name' => 'SFP 1', 'up' => false, 'enable' => true, 'media' => 'SFP+'],
                ],
                'lldp_table' => [['chassis_id' => 'aa:bb:cc:00:00:10', 'port_id' => 'Port 5', 'local_port_idx' => 2, 'system_name' => 'UDM-Pro']],
                'uplink' => ['uplink_mac' => 'aa:bb:cc:00:00:10', 'uplink_remote_port' => 5, 'port_idx' => 2, 'type' => 'wire'],
            ],
            [
                'mac' => 'aa:bb:cc:00:00:02', 'type' => 'uap', 'model' => 'U6Lite', 'name' => 'AP Flur', 'version' => '6.6.77', 'ip' => '10.0.0.3', 'state' => 1,
                'port_table' => [['port_idx' => 1, 'name' => 'Main', 'up' => true, 'speed' => 1000]],
                'uplink' => ['uplink_mac' => 'aa:bb:cc:00:00:01', 'uplink_remote_port' => 1, 'type' => 'wire'],
            ],
        ];
    }

    private function fakeLegacy(bool $legacyAvailable = true): void
    {
        $legacy = fn (array $data) => $legacyAvailable ? Http::response(['meta' => ['rc' => 'ok'], 'data' => $data]) : Http::response(['error' => 'Unauthorized'], 401);
        $official = fn (array $data) => Http::response(['offset' => 0, 'limit' => 200, 'count' => count($data), 'totalCount' => count($data), 'data' => $data]);
        Http::fake([
            self::BASE.'/integration/v1/sites?*' => $official([['id' => 's1', 'internalReference' => 'default', 'name' => 'Default']]),
            self::BASE.'/api/s/default/stat/device' => fn () => $legacy($this->devices),
            self::BASE.'/api/s/default/rest/networkconf' => $legacy([
                ['_id' => 'n-lan', 'name' => 'Default', 'purpose' => 'corporate', 'ip_subnet' => '10.0.0.1/24', 'dhcpd_enabled' => true, 'dhcpd_start' => '10.0.0.100', 'dhcpd_stop' => '10.0.0.200'],
                ['_id' => 'n-office', 'name' => 'Office', 'purpose' => 'corporate', 'vlan_enabled' => true, 'vlan' => '10', 'ip_subnet' => '10.0.10.1/24', 'domain_name' => 'office.lan', 'dhcpd_dns_1' => '10.0.10.1'],
                ['_id' => 'n-guest', 'name' => 'Gast', 'purpose' => 'guest', 'vlan_enabled' => true, 'vlan' => 30, 'ip_subnet' => '192.168.30.1/24'],
                ['_id' => 'n-wan', 'name' => 'Internet', 'purpose' => 'wan'],
            ]),
            self::BASE.'/api/s/default/rest/portconf' => $legacy([
                ['_id' => 'pc-office', 'name' => 'Office', 'forward' => 'customize', 'native_networkconf_id' => 'n-office', 'tagged_networkconf_ids' => ['n-guest']],
                ['_id' => 'pc-all', 'name' => 'All', 'forward' => 'all', 'native_networkconf_id' => 'n-lan'],
            ]),
            self::BASE.'/api/s/default/rest/wlanconf' => fn () => $legacy($this->wlans),
            self::BASE.'/api/s/default/stat/sta' => $legacy([
                ['mac' => 'de:ad:be:ef:00:01', 'ip' => '10.0.10.50', 'hostname' => 'drucker-eg', 'sw_mac' => 'aa:bb:cc:00:00:01', 'sw_port' => 1, 'is_wired' => true, 'last_seen' => now()->timestamp],
                ['mac' => 'de:ad:be:ef:00:02', 'sw_mac' => 'ff:ff:ff:00:00:00', 'sw_port' => 4, 'is_wired' => true],
                ['mac' => 'de:ad:be:ef:00:03', 'is_wired' => false],
            ]),
            self::BASE.'/integration/v1/sites/s1/devices?*' => $official([
                ['id' => 'sw1', 'name' => 'Switch Keller', 'model' => 'USW-24-PoE', 'macAddress' => 'aa:bb:cc:00:00:01', 'ipAddress' => '10.0.0.2', 'state' => 'ONLINE', 'features' => ['switching']],
            ]),
            self::BASE.'/integration/v1/sites/s1/devices/sw1' => Http::response([
                'id' => 'sw1', 'firmwareVersion' => '7.1.68',
                'interfaces' => ['ports' => [['idx' => 1, 'state' => 'UP', 'connector' => 'RJ45', 'speedMbps' => 100], ['idx' => 25, 'state' => 'DOWN', 'connector' => 'SFPPLUS']]],
            ]),
            self::BASE.'/integration/v1/sites/s1/networks?*' => Http::response(['message' => 'Not Found'], 404),
        ]);
    }

    public function test_mapper_resolves_port_vlans_for_both_controller_models(): void
    {
        $vid = ['n-lan' => 1, 'n-office' => 10, 'n-guest' => 30, 'n-voice' => 40];

        // alt: Profil forward=customize
        $this->assertSame([10, [30]], UnifiMapper::legacyPortVlans([], ['forward' => 'customize', 'native_networkconf_id' => 'n-office', 'tagged_networkconf_ids' => ['n-guest']], $vid));
        // alt: forward=all → alle anderen Netze getaggt
        $this->assertSame([1, [10, 30, 40]], UnifiMapper::legacyPortVlans([], ['forward' => 'all', 'native_networkconf_id' => 'n-lan'], $vid));
        // neu: tagged_vlan_mgmt=custom mit Ausschlüssen, Port-Override vor Profil
        $this->assertSame([10, [40]], UnifiMapper::legacyPortVlans(
            ['native_networkconf_id' => 'n-office', 'tagged_vlan_mgmt' => 'custom', 'excluded_networkconf_ids' => ['n-lan', 'n-guest']],
            ['native_networkconf_id' => 'n-lan', 'tagged_vlan_mgmt' => 'auto'], $vid));
        $this->assertSame([30, []], UnifiMapper::legacyPortVlans(['native_networkconf_id' => 'n-guest', 'tagged_vlan_mgmt' => 'block_all'], null, $vid));
        // Sprach-VLAN wird getaggt ergänzt, deaktivierter Port hat keine VLANs
        $this->assertSame([10, [40]], UnifiMapper::legacyPortVlans(['forward' => 'native', 'native_networkconf_id' => 'n-office', 'voice_networkconf_id' => 'n-voice'], null, $vid));
        $this->assertSame([null, []], UnifiMapper::legacyPortVlans(['forward' => 'disabled'], null, $vid));

        $this->assertSame(['10.0.10.0/24', '10.0.10.1'], UnifiMapper::subnet('10.0.10.1/24'));
        $this->assertSame([null, null], UnifiMapper::subnet('kaputt'));
    }

    public function test_sync_documents_devices_ports_vlans_neighbors_and_clients(): void
    {
        $this->fakeLegacy();
        Vlan::create(['customer_id' => $this->customer->id, 'vid' => 30, 'name' => 'Gäste (eigener Name)']);

        $stats = app(UnifiSync::class)->run($this->console);

        $this->assertSame('legacy', $stats['api']);
        $this->assertSame(['devices' => 2, 'devices_created' => 1, 'ports_created' => 2, 'clients' => 1, 'clients_unmatched' => 1],
            array_intersect_key($stats, array_flip(['devices', 'devices_created', 'ports_created', 'clients', 'clients_unmatched'])));
        $this->assertSame('ok', $this->console->refresh()->last_sync_status);

        // Bestehender Switch: über MAC gefunden, Name und Ort bleiben, Ist-Felder gesetzt
        $switch = $this->switch->refresh();
        $this->assertSame('SW-CORE-01', $switch->name);
        $this->assertSame($this->rack->id, $switch->location_id);
        $this->assertSame(['7.1.66', '10.0.0.2', 'SN1', 'AA:BB:CC:00:00:01'], [$switch->firmware, $switch->mgmt_ip, $switch->serial, $switch->external_id]);
        $this->assertNotNull($switch->last_observed_at);

        $p1 = $this->port($switch, 'Port 1');
        $this->assertSame(['up', 'up', 1000, 3.2, '1'], [$p1->oper_status, $p1->admin_status, $p1->speed, (float) $p1->poe_power_w, $p1->external_id]);
        $this->assertSame([[10, false], [30, true]], $p1->vlans()->where('is_expected', false)->get()->map(fn ($v) => [$v->vlan, $v->tagged])->all());
        $this->assertSame(0, $p1->vlans()->where('is_expected', true)->count(), 'Soll bestehender Ports bleibt unberührt');

        $p3 = $this->port($switch, 'Port 3');
        $this->assertSame(['down', 'down', null], [$p3->oper_status, $p3->admin_status, $p3->speed]);
        $this->assertSame([30], $p3->vlans()->pluck('vlan')->all());

        // Port 9 (SFP) neu angelegt, Ist-VLANs als Soll übernommen
        $p9 = $this->port($switch, 'Port 9');
        $this->assertSame(['sfp', 'SFP 1'], [$p9->type, $p9->observed_name]);
        $this->assertSame([[1, false, false], [1, false, true], [10, true, false], [10, true, true], [30, true, false], [30, true, true]],
            $p9->vlans()->orderBy('vlan')->orderBy('is_expected')->get()->map(fn ($v) => [$v->vlan, $v->tagged, $v->is_expected])->all());

        // Neues Gerät im Eingangskorb
        $ap = Device::where('external_id', 'AA:BB:CC:00:00:02')->firstOrFail();
        $this->assertSame(['AP Flur', 'access_point', 'unifi', null, $this->site->id], [$ap->name, $ap->type, $ap->source, $ap->location_id, $ap->site_id]);
        $this->assertTrue(JournalEntry::where('subject_id', $ap->id)->where('action', 'device_discovered')->exists());

        // LLDP und Uplink (AP ohne LLDP, aber mit Uplink → Nachbar am einzigen Port)
        $uplink = $this->port($switch, 'Port 2')->neighbors()->sole();
        $this->assertSame(['AA:BB:CC:00:00:10', 'Port 5', 'UDM-Pro', 'unifi'], [$uplink->remote_chassis_id, $uplink->remote_port_id, $uplink->remote_sys_name, $uplink->source]);
        $this->assertSame('AA:BB:CC:00:00:01', $ap->ports()->sole()->neighbors()->sole()->remote_chassis_id);

        // Client am Port 1
        $node = $p1->nodes()->sole();
        $this->assertSame(['DE:AD:BE:EF:00:01', '10.0.10.50', 'drucker-eg', 'unifi'], [$node->mac_address, $node->ip, $node->hostname, $node->source]);

        // Netze: WAN ausgelassen, eigenes VLAN 30 nicht umbenannt, IP-Bereiche aus den Subnetzen
        $this->assertSame([1 => 'Default', 10 => 'Office', 30 => 'Gäste (eigener Name)'], Vlan::orderBy('vid')->pluck('name', 'vid')->all());
        $office = IpRange::where('cidr', '10.0.10.0/24')->sole();
        $this->assertSame(['10.0.10.1', 'office.lan', '10.0.10.1', 10], [$office->gateway, $office->dns_zone, $office->dns_servers, $office->vlan->vid]);
        $lan = IpRange::where('cidr', '10.0.0.0/24')->sole();
        $this->assertSame(['10.0.0.100', '10.0.0.200', 1], [$lan->dhcp_start, $lan->dhcp_end, $lan->vlan->vid]);
    }

    public function test_second_run_is_idempotent_and_journals_changes(): void
    {
        $this->fakeLegacy();
        $sync = app(UnifiSync::class);
        $sync->run($this->console);
        $counts = fn () => [Device::count(), DB::table('device_ports')->count(), DB::table('device_port_vlans')->count(), DevicePortNeighbor::count(), DevicePortNode::count(), Vlan::count(), IpRange::count()];
        $before = $counts();

        $this->devices[0]['version'] = '7.1.68';
        $this->devices[0]['port_table'][0]['portconf_id'] = 'pc-all';
        $this->devices[0]['lldp_table'] = [];
        $this->devices[0]['uplink'] = [];
        $stats = $sync->run($this->console);

        $this->assertSame(0, $stats['devices_created']);
        $this->assertSame(0, $stats['ports_created']);
        $this->assertSame('7.1.68', $this->switch->refresh()->firmware);
        $this->assertSame(1, JournalEntry::where('action', 'firmware_changed')->count());
        $vlanChange = JournalEntry::where('action', 'vlans_changed')->sole();
        $this->assertStringContainsString('Port 1: VLANs 10u, 30t → 1u, 10t, 30t', $vlanChange->message);
        $this->assertSame(0, $this->port($this->switch, 'Port 2')->neighbors()->count(), 'Nicht mehr gemeldete Nachbarn entfernt');
        [$devices, $ports, , , $nodes, $vlans, $ranges] = $counts();
        $this->assertSame([$before[0], $before[1], $before[4], $before[5], $before[6]], [$devices, $ports, $nodes, $vlans, $ranges]);
    }

    public function test_offline_devices_keep_their_port_state(): void
    {
        $this->fakeLegacy();
        $this->devices[0]['state'] = 0;

        app(UnifiSync::class)->run($this->console);

        $this->assertNull($this->switch->refresh()->last_observed_at);
        $this->assertNull($this->port($this->switch, 'Port 1')->oper_status);
        $this->assertSame(0, DevicePortNode::count(), 'Clients am Offline-Switch werden nicht zugeordnet');
    }

    public function test_falls_back_to_official_api_without_controller_api(): void
    {
        $this->fakeLegacy(legacyAvailable: false);

        $stats = app(UnifiSync::class)->run($this->console);

        $this->assertSame('official', $stats['api']);
        $this->console->refresh();
        $this->assertSame('partial', $this->console->last_sync_status);
        $this->assertStringContainsString('Controller-API nicht verfügbar', $this->console->last_sync_error);
        $this->assertSame('7.1.68', $this->switch->refresh()->firmware);
        $this->assertSame([100, 'up'], [$this->port($this->switch, 'Port 1')->speed, $this->port($this->switch, 'Port 1')->oper_status]);
        $this->assertSame('sfp', $this->port($this->switch, 'Port 25')->type);
        $this->assertSame(0, DB::table('device_port_vlans')->count(), 'Ohne VLAN-Daten bleiben Ist-VLANs unberührt');
    }

    public function test_unifi_devices_are_linked_to_the_cybertools_inventory(): void
    {
        $this->fakeLegacy();
        $inventory = CybertoolsDevice::create(['id' => 4711, 'customer_id' => $this->customer->id, 'serial_number' => 'X', 'mac_addresses' => ['AA:BB:CC:00:00:02']]);
        DB::table('cybertools_device_macs')->insert(['cybertools_device_id' => 4711, 'mac' => 'AA:BB:CC:00:00:02']);

        app(UnifiSync::class)->run($this->console);

        $this->assertSame($inventory->id, Device::where('external_id', 'AA:BB:CC:00:00:02')->value('cybertools_device_id'));
    }

    public function test_sync_endpoint_and_console_settings(): void
    {
        $this->fakeLegacy();
        $url = "/api/v1/unifi-consoles/{$this->console->id}";

        $this->actingAs($this->reader())->postJson("{$url}/sync")->assertForbidden();
        $this->actingAs($this->technician())->postJson("{$url}/sync")->assertOk()
            ->assertJsonPath('data.last_sync_status', 'ok')->assertJsonPath('stats.devices', 2)
            ->assertJsonMissingPath('data.api_key');

        $this->actingAs($this->admin())->patchJson($url, ['unifi_site' => 'Filiale', 'sync_enabled' => false])->assertOk()
            ->assertJsonPath('data.unifi_site', 'Filiale')->assertJsonPath('data.sync_enabled', false);
        $this->assertSame('k', $this->console->refresh()->api_key, 'Schlüssel bleibt ohne neue Angabe erhalten');

        $this->actingAs($this->technician())->postJson("{$url}/sync")->assertStatus(502)
            ->assertJsonPath('message', 'UniFi-Site „Filiale“ nicht gefunden (vorhanden: Default).')
            ->assertJsonPath('data.last_sync_status', 'failed');
    }

    public function test_unreachable_console_is_marked_failed(): void
    {
        Http::fake(fn () => throw new ConnectionException('timeout'));

        $this->artisan('unifi:sync')->assertFailed();

        $this->assertSame('failed', $this->console->refresh()->last_sync_status);
        $this->assertStringContainsString('nicht erreichbar', $this->console->last_sync_error);
    }

    public function test_sync_documents_wlans_and_journals_security_changes(): void
    {
        $this->fakeLegacy();
        $this->wlans[] = ['_id' => 'w-old', 'name' => 'Alt', 'security' => 'wpapsk', 'wpa_mode' => 'auto', 'wpa_enc' => 'tkip', 'vlan_enabled' => true, 'vlan' => 10];
        $this->wlans[] = ['_id' => 'w-new', 'name' => 'Neu', 'security' => 'wpaeap', 'wpa3_support' => true, 'wpa3_transition' => true, 'hide_ssid' => true];

        $stats = app(UnifiSync::class)->run($this->console);
        $this->assertSame([4, 4], [$stats['wlans'], $stats['wlans_created']]);

        $wlans = Wlan::query()->with('vlan')->orderBy('ssid')->get()->keyBy('ssid');
        $this->assertSame(['wpa_personal', 'wpa2', 'ccmp', 10, false], [$wlans['Firma']->security, $wlans['Firma']->protocol, $wlans['Firma']->encryption, $wlans['Firma']->vlan->vid, $wlans['Firma']->is_guest]);
        $this->assertSame(['open', null, true, false, 30], [$wlans['Gast']->security, $wlans['Gast']->protocol, $wlans['Gast']->is_guest, $wlans['Gast']->client_isolation, $wlans['Gast']->vlan->vid]);
        $this->assertSame('WPA Personal (PSK) · TKIP', $wlans['Alt']->securityLabel());
        $this->assertSame(['wpa_enterprise', 'wpa2_wpa3', true], [$wlans['Neu']->security, $wlans['Neu']->protocol, $wlans['Neu']->hidden]);

        // Absicherung geändert, eine SSID gelöscht
        $this->wlans[0]['security'] = 'open';
        array_pop($this->wlans);
        $stats = app(UnifiSync::class)->run($this->console);
        $this->assertSame([0, 1], [$stats['wlans_created'], $stats['wlans_removed']]);
        $this->assertNull(Wlan::query()->where('ssid', 'Neu')->first());
        $this->assertSame(['wlan_discovered' => 4, 'wlan_removed' => 1, 'wlan_security_changed' => 1],
            JournalEntry::query()->where('action', 'like', 'wlan_%')->get()->countBy('action')->sortKeys()->all());

        $this->actingAs($this->technician())->getJson("/api/v1/customers/{$this->customer->id}/wlans")->assertOk()
            ->assertJsonCount(3, 'data')->assertJsonPath('data.0.ssid', 'Alt')->assertJsonPath('data.1.security_label', 'Offen');
    }
}
