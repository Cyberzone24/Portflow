<?php

namespace Modules\Unifi\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Modules\Customers\Models\Customer;
use Modules\Unifi\Models\UnifiConsole;
use Modules\Unifi\Services\UnifiClient;
use Modules\Unifi\Services\UnifiProbe;
use Tests\TestCase;

class UnifiTest extends TestCase
{
    use RefreshDatabase;

    private const LOCAL = 'https://192.168.1.1/proxy/network';

    public function test_client_builds_local_cloud_and_self_hosted_urls(): void
    {
        $this->assertSame(self::LOCAL, UnifiClient::local('https://192.168.1.1/', 'k')->networkBase());
        $this->assertSame('https://ctrl.example:8443', UnifiClient::local('https://ctrl.example:8443', 'k', networkPath: '')->networkBase());
        $this->assertSame('https://api.ui.com/v1/connector/consoles/ABC%2F1/proxy/network', UnifiClient::cloud('ABC/1', 'k')->networkBase());
    }

    public function test_requests_carry_the_api_key(): void
    {
        Http::fake(['*' => Http::response(['applicationVersion' => '9.1.120'])]);

        UnifiClient::local('https://192.168.1.1', 'geheim')->integration('v1/info');

        Http::assertSent(fn (Request $r) => $r->url() === self::LOCAL.'/integration/v1/info' && $r->hasHeader('X-API-Key', 'geheim'));
    }

    public function test_integration_list_follows_offset_pagination(): void
    {
        Http::fake([
            self::LOCAL.'/integration/v1/sites/s1/clients?offset=0*' => Http::response(['offset' => 0, 'limit' => 2, 'count' => 2, 'totalCount' => 3, 'data' => [['id' => 'a'], ['id' => 'b']]]),
            self::LOCAL.'/integration/v1/sites/s1/clients?offset=2*' => Http::response(['offset' => 2, 'limit' => 2, 'count' => 1, 'totalCount' => 3, 'data' => [['id' => 'c']]]),
        ]);

        $result = UnifiClient::local('https://192.168.1.1', 'k')->integrationList('v1/sites/s1/clients', limit: 2);

        $this->assertSame(['a', 'b', 'c'], array_column($result['items'], 'id'));
        $this->assertSame(3, $result['total']);
    }

    /** Konsole mit offizieller API (Ports ohne VLAN/LLDP) und inoffizieller API (mit port_table und lldp_table) */
    private function fakeConsole(): void
    {
        $official = fn (array $data) => Http::response(['offset' => 0, 'limit' => 200, 'count' => count($data), 'totalCount' => count($data), 'data' => $data]);
        Http::fake([
            self::LOCAL.'/integration/v1/info' => Http::response(['applicationVersion' => '9.1.120']),
            self::LOCAL.'/integration/v1/sites?*' => $official([['id' => 's1', 'internalReference' => 'default', 'name' => 'Default']]),
            self::LOCAL.'/integration/v1/sites/s1/devices?*' => $official([
                ['id' => 'ap1', 'name' => 'AP Flur', 'model' => 'U6-Lite', 'macAddress' => 'aa:bb:cc:00:00:02', 'ipAddress' => '10.0.0.3', 'features' => ['accessPoint']],
                ['id' => 'sw1', 'name' => 'SW-CORE-01', 'model' => 'USW-Pro-24-PoE', 'macAddress' => 'aa:bb:cc:00:00:01', 'ipAddress' => '10.0.0.2', 'features' => ['switching'], 'firmwareVersion' => '7.1.66'],
            ]),
            self::LOCAL.'/integration/v1/sites/s1/devices/sw1' => Http::response([
                'id' => 'sw1', 'name' => 'SW-CORE-01', 'firmwareVersion' => '7.1.66',
                'interfaces' => ['ports' => [['idx' => 1, 'state' => 'UP', 'speedMbps' => 1000, 'poe' => ['standard' => '802.3at', 'state' => 'UP']]]],
            ]),
            self::LOCAL.'/integration/v1/sites/s1/devices/sw1/statistics/latest' => Http::response(['uptimeSec' => 100]),
            self::LOCAL.'/integration/v1/sites/s1/devices/ap1' => Http::response(['id' => 'ap1', 'interfaces' => ['radios' => [['frequencyGHz' => 5]]]]),
            self::LOCAL.'/integration/v1/sites/s1/devices/ap1/statistics/latest' => Http::response(['uptimeSec' => 50]),
            self::LOCAL.'/integration/v1/sites/s1/clients?*' => $official([['id' => 'c1', 'name' => 'Drucker', 'macAddress' => 'aa:bb:cc:dd:ee:ff', 'uplinkDeviceId' => 'sw1']]),
            self::LOCAL.'/integration/v1/sites/s1/networks?*' => Http::response(['message' => 'Not Found'], 404),
            self::LOCAL.'/integration/v1/sites/s1/wifi/broadcasts?*' => Http::response(['message' => 'Not Found'], 404),
            self::LOCAL.'/api/s/default/stat/device' => Http::response(['meta' => ['rc' => 'ok'], 'data' => [[
                'name' => 'SW-CORE-01', 'version' => '7.1.66',
                'port_table' => [['port_idx' => 1, 'up' => true, 'speed' => 1000, 'poe_power' => '3.2', 'portconf_id' => 'p1', 'native_networkconf_id' => 'n1']],
                'lldp_table' => [['chassis_id' => 'aa:bb:cc:00:00:09', 'port_id' => 'eth0', 'local_port_idx' => 1]],
                'uplink' => ['uplink_mac' => 'aa:bb:cc:00:00:10'],
            ]]]),
            self::LOCAL.'/api/s/default/stat/sta' => Http::response(['meta' => ['rc' => 'ok'], 'data' => [['mac' => 'aa:bb:cc:dd:ee:ff', 'sw_mac' => 'aa:bb:cc:00:00:01', 'sw_port' => 1]]]),
            self::LOCAL.'/api/s/default/rest/networkconf' => Http::response(['meta' => ['rc' => 'ok'], 'data' => [['name' => 'Office', 'vlan' => 10, 'ip_subnet' => '10.0.10.1/24']]]),
            self::LOCAL.'/api/s/default/rest/portconf' => Http::response(['meta' => ['rc' => 'ok'], 'data' => [['name' => 'Office', 'native_networkconf_id' => 'n1']]]),
            self::LOCAL.'/api/s/default/rest/wlanconf' => Http::response(['meta' => ['rc' => 'error', 'msg' => 'api.err.NoPermission'], 'data' => []], 401),
        ]);
    }

    public function test_probe_reports_what_each_api_delivers(): void
    {
        $this->fakeConsole();

        $report = (new UnifiProbe(UnifiClient::local('https://192.168.1.1', 'k'), deviceDetails: 1))->run();

        $this->assertSame('9.1.120', $report['application_version']);
        $capabilities = collect($report['capabilities'])->keyBy('key');
        $this->assertTrue($capabilities['switch_ports']['official']);
        $this->assertTrue($capabilities['port_poe']['official']);
        $this->assertFalse($capabilities['port_vlan']['official']);
        $this->assertTrue($capabilities['port_vlan']['legacy']);
        $this->assertFalse($capabilities['lldp']['official']);
        $this->assertTrue($capabilities['lldp']['legacy']);
        $this->assertTrue($capabilities['client_port']['official']);
        $this->assertTrue($capabilities['client_port']['legacy']);
        $this->assertTrue($capabilities['networks']['legacy']);
        $this->assertFalse($capabilities['networks']['official']);
        $this->assertFalse($capabilities['wlans']['legacy']);

        // Switch zuerst im Detail abgefragt, nicht der AP
        $paths = array_column($report['steps'], 'path');
        $this->assertContains('v1/sites/{siteId}/devices/{deviceId}', $paths);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/devices/sw1'));
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/devices/ap1'));

        // Fehlende Endpunkte sind dokumentiert, nicht abgebrochen
        $networks = collect($report['steps'])->firstWhere('path', 'v1/sites/{siteId}/networks');
        $this->assertSame(404, $networks['status']);
        $wlan = collect($report['steps'])->firstWhere('path', 's/{site}/rest/wlanconf');
        $this->assertSame(401, $wlan['status']);
    }

    public function test_report_contains_no_values_by_default(): void
    {
        $this->fakeConsole();

        $json = json_encode((new UnifiProbe(UnifiClient::local('https://192.168.1.1', 'k')))->run());

        $this->assertStringNotContainsString('SW-CORE-01', $json);
        $this->assertStringNotContainsString('aa:bb:cc:dd:ee:ff', $json);
        $this->assertStringNotContainsString('10.0.0.2', $json);
        $this->assertStringContainsString('interfaces.ports[].speedMbps', $json);
    }

    public function test_samples_are_masked(): void
    {
        $probe = new UnifiProbe(UnifiClient::local('https://x', 'k'), withSamples: true);

        $this->assertSame(
            ['name' => '***', 'macAddress' => 'aa:bb:cc:xx:xx:xx', 'ipAddress' => '10.0.x.x', 'state' => 'UP', 'serial' => '***'],
            $probe->mask(['name' => 'SW', 'macAddress' => 'aa:bb:cc:dd:ee:ff', 'ipAddress' => '10.0.0.2', 'state' => 'UP', 'serial' => 'SN1']),
        );
    }

    public function test_probe_command_writes_report_and_does_not_need_key_on_command_line(): void
    {
        Storage::fake('local');
        $this->fakeConsole();
        putenv('UNIFI_PROBE_KEY=geheim');

        try {
            $this->artisan('unifi:probe', ['--url' => 'https://192.168.1.1', '--devices' => 1])->assertSuccessful();
        } finally {
            putenv('UNIFI_PROBE_KEY');
        }

        $files = Storage::disk('local')->files('unifi-probe');
        $this->assertCount(1, $files);
        $report = json_decode(Storage::disk('local')->get($files[0]), true);
        $this->assertSame('local', $report['target']['mode']);
        Http::assertSent(fn (Request $r) => $r->hasHeader('X-API-Key', 'geheim'));
    }

    public function test_unreachable_console_is_reported(): void
    {
        Http::fake(fn () => throw new ConnectionException('Connection refused'));

        $report = (new UnifiProbe(UnifiClient::local('https://192.168.1.1', 'k')))->run();

        $this->assertSame(0, $report['steps'][0]['status']);
        $this->assertStringContainsString('nicht erreichbar', $report['steps'][0]['error']);
    }

    public function test_consoles_store_the_key_encrypted_and_never_return_it(): void
    {
        $customer = Customer::factory()->create();
        $this->actingAs($this->admin());

        $id = $this->postJson("/api/v1/customers/{$customer->id}/unifi-consoles", [
            'name' => 'UDM Pro', 'mode' => 'cloud', 'console_id' => 'ABC123', 'api_key' => 'super-geheim',
        ])->assertCreated()->assertJsonMissingPath('data.api_key')->json('data.id');

        $this->assertStringNotContainsString('super-geheim', (string) DB::table('unifi_consoles')->value('api_key'));
        $this->assertSame('super-geheim', UnifiConsole::find($id)->api_key);
        $this->getJson("/api/v1/customers/{$customer->id}/unifi-consoles")->assertOk()
            ->assertJsonPath('data.0.console_id', 'ABC123')->assertJsonMissingPath('data.0.api_key');
    }

    public function test_only_integration_managers_add_consoles(): void
    {
        $customer = Customer::factory()->create();

        $this->actingAs($this->technician())->postJson("/api/v1/customers/{$customer->id}/unifi-consoles", [
            'name' => 'UDM', 'mode' => 'local', 'base_url' => 'https://10.0.0.1', 'api_key' => 'k',
        ])->assertForbidden();
    }

    public function test_console_connection_test(): void
    {
        $customer = Customer::factory()->create();
        $console = UnifiConsole::create(['customer_id' => $customer->id, 'name' => 'UDM', 'mode' => 'local', 'base_url' => 'https://192.168.1.1', 'api_key' => 'k']);
        $this->fakeConsole();

        $this->actingAs($this->admin())->postJson("/api/v1/unifi-consoles/{$console->id}/test")->assertOk()
            ->assertJson(['ok' => true, 'application_version' => '9.1.120', 'sites' => 1]);
    }
}
