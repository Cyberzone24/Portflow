<?php

namespace Modules\Automation\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Automation\Models\AutomationTarget;
use Modules\Automation\Models\DeviceConfig;
use Modules\Automation\Services\ConfigBackups;
use Modules\Customers\Models\Customer;
use Modules\Network\Models\Device;
use Modules\Network\Models\JournalEntry;
use Modules\Network\Tests\NetworkFixtures;
use Modules\Sensors\Models\SensorJob;
use Tests\TestCase;

class ConfigBackupTest extends TestCase
{
    use NetworkFixtures, RefreshDatabase;

    private Device $sw;

    private const CONFIG_V1 = "!Software Version V200R019C10SPC500\r\n!Last configuration was updated at 2026-12-01 10:00:00+01:00\r\n#\r\nsysname SW-ACC-01\r\n#\r\nvlan batch 10 20\r\n#\r\ninterface GigabitEthernet0/0/1\r\n port default vlan 10\r\n#\r\nsnmp-agent community read cipher %^%#geheim%^%#\r\n#\r\nreturn";

    protected function setUp(): void
    {
        parent::setUp();
        config(['sensors.poll_wait_seconds' => 0]);
        $this->buildNetwork(Customer::factory()->create());
        $this->sw = Device::factory()->in($this->rack)->type('switch')->create(['name' => 'SW-ACC-01', 'mgmt_ip' => '10.0.0.5']);
        AutomationTarget::create(['customer_id' => $this->customer->id, 'device_id' => $this->sw->id, 'profile' => 'huawei_access_no_commit',
            'username' => 'pf-backup', 'password' => 'Ssh-Geheim-1']);
    }

    private function sensorToken(array $capabilities): array
    {
        $res = $this->actingAs($this->technician())->postJson("/api/v1/customers/{$this->customer->id}/sensors", ['name' => 'Sensor', 'site_id' => $this->site->id])->assertCreated();
        $token = $this->postJson('/api/sensor/v1/enroll', ['token' => $res->json('data.enrollment_token'), 'capabilities' => $capabilities])->assertCreated()->json('data.token');
        app('auth')->forgetGuards();

        return ['Authorization' => "Bearer {$token}"];
    }

    /** Sicherung beauftragen, vom Sensor abholen und mit dieser Konfiguration abschließen */
    private function runBackup(array $sensor, string $config, string $status = 'done', ?string $error = null): array
    {
        $this->actingAs($this->technician())->postJson("/api/v1/devices/{$this->sw->id}/configs/fetch")->assertStatus(202);
        app('auth')->forgetGuards();
        $job = $this->withHeaders($sensor)->getJson('/api/sensor/v1/jobs/next?wait=0')->assertOk()->json('data');
        $this->withHeaders($sensor)->postJson("/api/sensor/v1/jobs/{$job['id']}/result", ['status' => $status, 'error' => $error,
            'result' => $status === 'done' ? ['config' => $config, 'host_key' => 'SHA256:'.str_repeat('B', 43), 'scanner' => 'paramiko 3.5'] : []])->assertOk();
        app('auth')->forgetGuards();

        return $job;
    }

    public function test_backup_stores_versions_only_on_change_encrypted_and_diffs(): void
    {
        $sensor = $this->sensorToken(['discovery', 'automation', 'config_backup']);
        $tech = $this->technician();

        $job = $this->runBackup($sensor, self::CONFIG_V1);
        $this->assertSame('config_backup', $job['type']);
        $this->assertSame('display current-configuration', $job['params']['command']);
        $this->assertSame(['password' => 'Ssh-Geheim-1'], $job['params']['credentials']);
        $this->assertArrayNotHasKey('enter', $job['params']['profile'], 'Nur lesen, kein Konfigurationsmodus');

        $v1 = DeviceConfig::sole();
        $this->assertSame(11, $v1->lines, 'Wechselnde Kopfzeilen entfernt');
        $this->assertStringStartsWith("#\nsysname", $v1->content);
        $this->assertStringNotContainsString("\r", $v1->content);
        // Verschlüsselt in der Datenbank, nicht im Sensor-Job
        $this->assertStringNotContainsString('sysname', (string) DB::table('device_configs')->value('content'));
        $this->assertStringNotContainsString('sysname', json_encode(SensorJob::find($job['id'])->result));
        $this->assertSame('SHA256:'.str_repeat('B', 43), AutomationTarget::sole()->host_key);

        // Gleicher Stand mit anderem Zeitstempel: keine neue Version
        $this->runBackup($sensor, str_replace('2026-12-01 10:00:00', '2026-12-02 03:00:00', self::CONFIG_V1));
        $this->assertSame(1, DeviceConfig::count());

        // Geänderter Stand: neue Version mit Zählung, Journal
        $v2config = str_replace(" port default vlan 10\r\n", " port default vlan 20\r\n description Drucker\r\n", self::CONFIG_V1);
        $this->runBackup($sensor, $v2config);
        $v2 = DeviceConfig::query()->newest()->first();
        $this->assertSame([2, 1], [$v2->added, $v2->removed]);
        $this->assertTrue(JournalEntry::query()->where('action', 'config_changed')->exists());

        $list = $this->actingAs($tech)->getJson("/api/v1/devices/{$this->sw->id}/configs")->assertOk();
        $this->assertCount(2, $list->json('data'));
        $this->assertSame('ok', $list->json('target.backup_status'));
        $this->assertArrayNotHasKey('content', $list->json('data.0'));

        $diff = $this->actingAs($tech)->getJson("/api/v1/device-configs/{$v2->id}/diff")->assertOk()->json('data');
        $this->assertSame($v1->id, $diff['from']['id']);
        $this->assertSame([2, 1], [$diff['added'], $diff['removed']]);
        $changed = collect($diff['hunks'])->flatten(1)->where('type', '!=', ' ')->pluck('text')->all();
        $this->assertSame([' port default vlan 10', ' port default vlan 20', ' description Drucker'], $changed);

        $unified = $this->actingAs($tech)->get("/api/v1/device-configs/{$v2->id}/diff?format=unified")->assertOk();
        $this->assertStringContainsString("- port default vlan 10\n+ port default vlan 20", $unified->getContent());
        $this->actingAs($tech)->get("/api/v1/device-configs/{$v1->id}?download=1")->assertOk()
            ->assertHeader('Content-Type', 'text/plain; charset=utf-8')->assertSee('sysname SW-ACC-01');
    }

    public function test_permissions_lock_and_failures(): void
    {
        $sensor = $this->sensorToken(['discovery', 'automation', 'config_backup']);
        $this->runBackup($sensor, self::CONFIG_V1);
        $v1 = DeviceConfig::sole();

        // Leser sehen keine Konfigurationen (Passwort-Hashes, Communities)
        $reader = $this->reader();
        $reader->customers()->attach($this->customer);
        $this->actingAs($reader)->getJson("/api/v1/devices/{$this->sw->id}/configs")->assertForbidden();
        $this->actingAs($reader)->getJson("/api/v1/device-configs/{$v1->id}")->assertForbidden();
        $this->actingAs($reader)->postJson("/api/v1/devices/{$this->sw->id}/configs/fetch")->assertForbidden();

        // Nur eine offene Sicherung je Gerät
        $tech = $this->technician();
        $this->actingAs($tech)->postJson("/api/v1/devices/{$this->sw->id}/configs/fetch")->assertStatus(202);
        $this->actingAs($tech)->postJson("/api/v1/devices/{$this->sw->id}/configs/fetch")->assertStatus(422);
        app('auth')->forgetGuards();

        // Fehler landet am Zugang, Versionen bleiben
        $job = $this->withHeaders($sensor)->getJson('/api/sensor/v1/jobs/next?wait=0')->assertOk()->json('data');
        $this->withHeaders($sensor)->postJson("/api/sensor/v1/jobs/{$job['id']}/result", ['status' => 'failed', 'error' => 'SSH-Anmeldung fehlgeschlagen'])->assertOk();
        $target = AutomationTarget::sole();
        $this->assertSame(['failed', 'SSH-Anmeldung fehlgeschlagen'], [$target->backup_status, $target->backup_error]);
        $this->assertSame(1, DeviceConfig::count());

        // Kein Vergleich ohne Vorversion
        $this->actingAs($tech)->getJson("/api/v1/device-configs/{$v1->id}/diff")->assertNotFound();
    }

    public function test_nightly_queue_skips_disabled_targets_and_needs_capable_sensor(): void
    {
        $this->sensorToken(['discovery', 'automation']); // alter Sensor ohne Sicherung
        $this->assertSame(['queued' => 0, 'failed' => 1], app(ConfigBackups::class)->queueDue());
        $this->assertStringContainsString('Sensor', AutomationTarget::sole()->backup_error);

        $this->sensorToken(['discovery', 'automation', 'config_backup']);
        AutomationTarget::query()->update(['backup' => false]);
        $this->assertSame(['queued' => 0, 'failed' => 0], app(ConfigBackups::class)->queueDue());
        AutomationTarget::query()->update(['backup' => true]);
        $this->assertSame(['queued' => 1, 'failed' => 0], app(ConfigBackups::class)->queueDue());
    }
}
