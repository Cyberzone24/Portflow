<?php

namespace Modules\Automation\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Modules\Automation\Models\AutomationChange;
use Modules\Automation\Models\AutomationTarget;
use Modules\Automation\Services\AutomationTemplates;
use Modules\Customers\Models\Customer;
use Modules\Network\Models\Connection;
use Modules\Network\Models\Device;
use Modules\Network\Models\DevicePort;
use Modules\Network\Models\JournalEntry;
use Modules\Network\Tests\NetworkFixtures;
use Modules\Sensors\Models\ScanPolicy;
use Modules\Sensors\Models\SensorJob;
use Modules\Snmp\Models\SnmpTarget;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class AutomationTest extends TestCase
{
    use NetworkFixtures, RefreshDatabase;

    private Device $sw;

    private DevicePort $gi1;

    protected function setUp(): void
    {
        parent::setUp();
        config(['sensors.poll_wait_seconds' => 0]);
        $this->buildNetwork(Customer::factory()->create());
        $this->sw = Device::factory()->in($this->rack)->type('switch')->withPorts(['GE0/0/1', 'GE0/0/2'])
            ->create(['name' => 'SW-ACC-01', 'mgmt_ip' => '10.0.0.5']);
        $this->gi1 = $this->port($this->sw, 'GE0/0/1');
        $this->gi1->update(['observed_name' => 'GigabitEthernet0/0/1', 'admin_status' => 'up']);
        $this->gi1->vlans()->createMany([
            ['vlan' => 10, 'tagged' => false, 'is_expected' => false],
            ['vlan' => 20, 'tagged' => false, 'is_expected' => true],
        ]);
        // Kabelweg Switch → Patchfeld → Dose → PC (für die Beschreibung)
        $outlet = Device::factory()->in($this->room)->type('net_outlet')->withPorts(['A'])->create(['name' => 'D-1.04-1']);
        $pc = Device::factory()->in($this->room)->type('client')->withPorts(['eth0'])->create(['name' => 'PC-Büro']);
        Connection::factory()->between($this->gi1, $this->port($this->patchpanel, '1.4/G.13'))->create();
        Connection::factory()->between($this->port($this->patchpanel, '1.4/G.13'), $this->port($outlet, 'A'))->create();
        Connection::factory()->between($this->port($outlet, 'A'), $this->port($pc, 'eth0'))->create();
    }

    private function sensorToken(array $capabilities = ['discovery', 'automation', 'snmp']): string
    {
        $res = $this->actingAs($this->technician())->postJson("/api/v1/customers/{$this->customer->id}/sensors", ['name' => 'Sensor', 'site_id' => $this->site->id])->assertCreated();
        $token = $this->postJson('/api/sensor/v1/enroll', ['token' => $res->json('data.enrollment_token'), 'capabilities' => $capabilities])->assertCreated()->json('data.token');
        app('auth')->forgetGuards();

        return $token;
    }

    private function target(array $attrs = []): AutomationTarget
    {
        return AutomationTarget::create($attrs + ['customer_id' => $this->customer->id, 'device_id' => $this->sw->id, 'profile' => 'huawei_access_no_commit',
            'username' => 'pf-automation', 'password' => 'Ssh-Geheim-1']);
    }

    private function sensor(string $token): array
    {
        return ['Authorization' => "Bearer {$token}"];
    }

    public function test_templates_render_with_validation_context_and_rollback(): void
    {
        $t = app(AutomationTemplates::class);
        $r = $t->render('huawei_access_no_commit', 'set_port_pvid', ['vlan_id' => '30'], $this->gi1);
        $this->assertSame(['interface GigabitEthernet0/0/1', 'port link-type access', 'port default vlan 30', 'quit'], $r['commands']);
        $this->assertSame(['interface GigabitEthernet0/0/1', 'port default vlan 10', 'quit'], $r['rollback']);

        // Beschreibung nach Konvention aus dem Kabelweg, ASCII ohne Umlaute
        $d = $t->render('huawei_access_no_commit', 'set_port_description', [], $this->gi1);
        $this->assertSame('description PF|PP-A1 1.4/G.13|D-1.04-1|PC-Buro', $d['commands'][1]);

        // Optionale Zeile entfällt, VLAN-Listen im Format des Profils
        $trunk = $t->render('huawei_access_no_commit', 'set_trunk_allowed_vlans', ['interface' => 'GigabitEthernet0/0/2', 'allowed_vlans' => '30-40, 10;20'], null);
        $this->assertContains('port trunk allow-pass vlan 10 20 30 to 40', $trunk['commands']);
        $this->assertNotContains('port trunk pvid vlan ', $trunk['commands']);
        $cisco = $t->render('cisco_ios', 'set_trunk_allowed_vlans', ['interface' => 'Gi1/0/2', 'allowed_vlans' => '10 20 30 to 40', 'pvid' => '99'], null);
        $this->assertContains('switchport trunk allowed vlan 10,20,30-40', $cisco['commands']);
        $this->assertContains('switchport trunk native vlan 99', $cisco['commands']);

        // Ohne Kabelweg keine leere Beschreibung nach Konvention
        try {
            $t->render('huawei_access_no_commit', 'set_port_description', [], $this->port($this->sw, 'GE0/0/2'));
            $this->fail('Beschreibung ohne Kabelweg erwartet einen Fehler');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('kein Kabelweg', $e->errors()['variables.description'][0]);
        }

        // Kein Rückbau ohne bekannten Ist-Zustand
        $noPrev = $t->render('huawei_access_no_commit', 'shutdown_port', [], $this->port($this->sw, 'GE0/0/2'));
        $this->assertSame([], $noPrev['rollback']);
        $this->assertNotEmpty($noPrev['warnings']);

        // Soll übernehmen: nur ungetaggt → Access
        $this->assertSame(['set_port_pvid', ['vlan_id' => '20']], $t->fromExpected($this->gi1));
    }

    public function test_poe_cycle_needs_poe_and_a_sensor_with_directives(): void
    {
        $t = app(AutomationTemplates::class);
        $tech = $this->technician();
        $this->target();
        $url = "/api/v1/devices/{$this->sw->id}/automation/changes";

        // Ohne PoE (Doku oder Ist) abgelehnt
        $this->actingAs($tech)->postJson($url, ['template' => 'poe_cycle', 'port_id' => $this->gi1->id])->assertStatus(422)->assertJsonFragment(['message' => 'Port „GE0/0/1“ hat laut Doku und Ist-Daten kein PoE.']);

        $this->gi1->update(['poe_power_w' => 6.4]);
        $r = $t->render('huawei_core_commit', 'poe_cycle', [], $this->gi1->fresh());
        $this->assertSame(['interface GigabitEthernet0/0/1', 'undo poe enable', 'quit', '@commit', '@pause 5', 'interface GigabitEthernet0/0/1', 'poe enable', 'quit'], $r['commands']);
        $this->assertSame(['interface GigabitEthernet0/0/1', 'poe enable', 'quit'], $r['rollback']);
        $cisco = $t->render('cisco_ios', 'poe_cycle', ['off_seconds' => '15'], $this->gi1->fresh());
        $this->assertSame(['interface GigabitEthernet0/0/1', 'power inline never', 'exit', '@pause 15', 'interface GigabitEthernet0/0/1', 'power inline auto', 'exit'], $cisco['commands']);
        $this->actingAs($tech)->postJson($url, ['template' => 'poe_cycle', 'port_id' => $this->gi1->id, 'variables' => ['off_seconds' => '600']])->assertJsonValidationErrors('variables.off_seconds');

        // Alter Sensor ohne Anweisungen: bleibt vorgemerkt; aktueller Sensor bekommt den Auftrag
        $this->sensorToken(['automation']);
        $this->actingAs($tech)->postJson($url, ['template' => 'poe_cycle', 'port_id' => $this->gi1->id, 'execute' => true])
            ->assertStatus(422)->assertJsonFragment(['status' => 'pending']);
        $this->sensorToken(['automation', 'automation_directives']);
        $job = $this->actingAs($tech)->postJson($url, ['template' => 'poe_cycle', 'port_id' => $this->gi1->id, 'execute' => true])->assertCreated()->json('job_id');
        $this->assertNotNull($job);
        $this->assertContains('@pause 5', SensorJob::find($job)->params['changes'][0]['commands']);
    }

    public function test_injection_and_invalid_values_are_rejected(): void
    {
        $this->target();
        $tech = $this->technician();
        $bad = [
            ['set_port_pvid', ['interface' => 'Gi0/0/1', 'vlan_id' => '5000'], 'variables.vlan_id'],
            ['set_port_pvid', ['interface' => "Gi0/0/1\nsave", 'vlan_id' => '10'], 'variables.interface'],
            ['set_port_description', ['interface' => 'Gi0/0/1', 'description' => "ok\nundo vlan all"], 'variables.description'],
            ['set_port_description', ['interface' => 'Gi0/0/1', 'description' => 'what?'], 'variables.description'],
            ['set_trunk_allowed_vlans', ['interface' => 'Gi0/0/1', 'allowed_vlans' => '10; reboot'], 'variables.allowed_vlans'],
        ];
        foreach ($bad as [$template, $vars, $field]) {
            $this->actingAs($tech)->postJson("/api/v1/devices/{$this->sw->id}/automation/changes", ['template' => $template, 'variables' => $vars])
                ->assertStatus(422)->assertJsonValidationErrors($field);
        }
        $this->assertSame(0, AutomationChange::count());
    }

    public function test_target_secrets_are_write_only_and_permissions_enforced(): void
    {
        $admin = $this->admin();
        $this->actingAs($this->technician())->putJson("/api/v1/devices/{$this->sw->id}/automation", ['profile' => 'huawei_access_no_commit', 'username' => 'x', 'password' => 'y'])->assertForbidden();
        $this->actingAs($admin)->putJson("/api/v1/devices/{$this->sw->id}/automation", ['profile' => 'huawei_access_no_commit', 'username' => 'pf'])
            ->assertStatus(422)->assertJsonValidationErrors('password');
        $res = $this->actingAs($admin)->putJson("/api/v1/devices/{$this->sw->id}/automation", ['profile' => 'huawei_access_no_commit', 'username' => 'pf', 'password' => 'Ssh-Geheim-1'])->assertCreated();
        $this->assertStringNotContainsString('Ssh-Geheim-1', $res->getContent());
        $this->assertTrue($res->json('data.has_password'));

        // Leeres Passwort behält den Wert; Wechsel auf Schlüssel verwirft das Passwort
        $this->actingAs($admin)->putJson("/api/v1/devices/{$this->sw->id}/automation", ['password' => '', 'strategy' => 'rollback'])->assertOk();
        $this->assertSame('Ssh-Geheim-1', AutomationTarget::first()->password);
        $this->actingAs($admin)->putJson("/api/v1/devices/{$this->sw->id}/automation", ['auth_method' => 'key', 'private_key' => "-----BEGIN OPENSSH PRIVATE KEY-----\nabc\n-----END OPENSSH PRIVATE KEY-----"])
            ->assertOk()->assertJsonPath('data.auth_method', 'key')->assertJsonPath('data.has_password', false);
        $this->assertStringNotContainsString('Geheim', json_encode(Activity::all()->pluck('properties')));

        // Leser sieht den Zugang, darf aber nichts ausführen
        $reader = $this->reader();
        $reader->customers()->attach($this->customer);
        $this->actingAs($reader)->getJson("/api/v1/devices/{$this->sw->id}/automation")->assertOk()->assertJsonPath('can.execute', false);
        $this->actingAs($reader)->postJson("/api/v1/devices/{$this->sw->id}/automation/changes", ['template' => 'shutdown_port', 'port_id' => $this->gi1->id])->assertForbidden();
    }

    public function test_full_run_through_sensor_with_host_key_tofu(): void
    {
        $token = $this->sensorToken();
        $target = $this->target();
        SnmpTarget::create(['customer_id' => $this->customer->id, 'device_id' => $this->sw->id, 'version' => '2c', 'community' => 'c-123']);
        $tech = $this->technician();

        $preview = $this->actingAs($tech)->postJson("/api/v1/devices/{$this->sw->id}/automation/preview", ['from_expected' => true, 'port_id' => $this->gi1->id])->assertOk();
        $this->assertSame(['screen-length 0 temporary', 'system-view', 'interface GigabitEthernet0/0/1', 'port link-type access', 'port default vlan 20', 'quit', 'return', 'save'], $preview->json('data.session'));
        $this->assertSame(0, AutomationChange::count());

        $c1 = $this->actingAs($tech)->postJson("/api/v1/devices/{$this->sw->id}/automation/changes", ['from_expected' => true, 'port_id' => $this->gi1->id])->assertCreated()->json('data');
        $c2 = $this->actingAs($tech)->postJson("/api/v1/devices/{$this->sw->id}/automation/changes", ['template' => 'set_port_description', 'port_id' => $this->gi1->id])->assertCreated()->json('data');
        $this->assertSame('pending', $c1['status']);

        $this->actingAs($tech)->postJson("/api/v1/devices/{$this->sw->id}/automation/execute")->assertStatus(202)->assertJsonPath('changes', 2);
        // Sperre: zweiter Lauf, solange einer offen ist
        $this->actingAs($tech)->postJson("/api/v1/devices/{$this->sw->id}/automation/changes", ['template' => 'shutdown_port', 'port_id' => $this->gi1->id, 'execute' => true])
            ->assertStatus(422)->assertJsonPath('data.status', 'pending');
        app('auth')->forgetGuards();

        $job = $this->withHeaders($this->sensor($token))->getJson('/api/sensor/v1/jobs/next?wait=0')->assertOk()->json('data');
        $this->assertSame('automation', $job['type']);
        $this->assertSame(['password' => 'Ssh-Geheim-1'], $job['params']['credentials']);
        $this->assertNull($job['params']['host_key']);
        $this->assertSame([$c1['id'], $c2['id']], array_column($job['params']['changes'], 'id'));
        $this->assertStringNotContainsString('Ssh-Geheim-1', json_encode(SensorJob::find($job['id'])->params));

        $fp = 'SHA256:'.str_repeat('A', 43);
        $this->withHeaders($this->sensor($token))->postJson("/api/sensor/v1/jobs/{$job['id']}/result", ['status' => 'done', 'result' => [
            'ok' => false, 'saved' => true, 'committed' => null, 'host_key' => $fp, 'warnings' => [], 'transcript' => '>> system-view',
            'changes' => [
                ['id' => $c1['id'], 'status' => 'done', 'commands' => [['command' => 'interface GigabitEthernet0/0/1', 'status' => 'ok', 'output' => '']]],
                ['id' => $c2['id'], 'status' => 'failed', 'commands' => [['command' => 'description PF|x', 'status' => 'error', 'output' => "Error: Wrong parameter found at '^' position."]]],
            ],
        ]])->assertOk();

        $this->assertSame('done', AutomationChange::find($c1['id'])->status);
        $failed = AutomationChange::find($c2['id']);
        $this->assertSame('failed', $failed->status);
        $this->assertStringContainsString('Wrong parameter', $failed->error);
        $target->refresh();
        $this->assertSame($fp, $target->host_key);
        $this->assertSame('partial', $target->last_status);
        $this->assertTrue(JournalEntry::where('action', 'automation_done')->where('subject_id', $this->gi1->id)->exists());
        $this->assertTrue(JournalEntry::where('action', 'automation_host_key')->exists());
        // SNMP-Abfrage zur Aktualisierung des Ist wurde eingereiht
        $this->assertTrue(SensorJob::where('type', 'snmp')->where('status', 'queued')->exists());
        SensorJob::where('type', 'snmp')->delete();

        // Nächster Lauf bekommt den gespeicherten Host-Key mit
        $this->actingAs($tech)->postJson("/api/v1/devices/{$this->sw->id}/automation/execute")->assertStatus(202);
        app('auth')->forgetGuards();
        $next = $this->withHeaders($this->sensor($token))->getJson('/api/sensor/v1/jobs/next?wait=0')->assertOk()->json('data');
        $this->assertSame($fp, $next['params']['host_key']);

        // Verbindung scheitert → Änderungen bleiben vorgemerkt
        $this->withHeaders($this->sensor($token))->postJson("/api/sensor/v1/jobs/{$next['id']}/result", ['status' => 'failed', 'error' => 'Host-Key von 10.0.0.5 hat sich geändert'])->assertOk();
        $shutdown = AutomationChange::where('template', 'shutdown_port')->first();
        $this->assertSame('pending', $shutdown->status);
        $this->assertStringContainsString('Host-Key', $shutdown->error);
        $this->assertSame('failed', $target->refresh()->last_status);
    }

    public function test_stuck_changes_are_reconciled_and_cancel_only_pending(): void
    {
        $this->sensorToken();
        $this->target();
        $tech = $this->technician();
        $c = $this->actingAs($tech)->postJson("/api/v1/devices/{$this->sw->id}/automation/changes", ['template' => 'no_shutdown_port', 'port_id' => $this->gi1->id, 'execute' => true])->assertCreated()->json('data');
        $this->assertSame('queued', $c['status']);
        $this->actingAs($tech)->deleteJson("/api/v1/automation-changes/{$c['id']}")->assertStatus(422);

        SensorJob::query()->update(['status' => 'expired', 'finished_at' => now()]);
        $this->actingAs($tech)->getJson("/api/v1/devices/{$this->sw->id}/automation")->assertOk()->assertJsonPath('changes.0.status', 'pending');
        $this->actingAs($tech)->deleteJson("/api/v1/automation-changes/{$c['id']}")->assertNoContent();
        $this->assertSame('cancelled', AutomationChange::find($c['id'])->status);
        $this->actingAs($tech)->getJson("/api/v1/customers/{$this->customer->id}/automation/changes?status=open")->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_stack_member_ports_use_master_access(): void
    {
        $master = Device::factory()->in($this->rack)->type('switch')->create(['name' => 'SW-STK', 'mgmt_ip' => '10.0.0.9', 'stack_group' => 's1', 'stack_unit' => 1]);
        $member = Device::factory()->in($this->rack)->type('switch')->withPorts(['GE1/0/1'])->create(['name' => 'SW-STK-2', 'stack_group' => 's1', 'stack_unit' => 2]);
        $this->target(['device_id' => $master->id]);
        $res = $this->actingAs($this->technician())->postJson("/api/v1/devices/{$member->id}/automation/changes", [
            'template' => 'set_port_pvid', 'port_id' => $this->port($member, 'GE1/0/1')->id, 'variables' => ['interface' => 'GigabitEthernet1/0/1', 'vlan_id' => '30'],
        ])->assertCreated();
        $this->assertSame($master->id, AutomationChange::find($res->json('data.id'))->device_id);
        // Port eines fremden Geräts wird abgelehnt
        $this->actingAs($this->technician())->postJson("/api/v1/devices/{$member->id}/automation/changes", ['template' => 'shutdown_port', 'port_id' => $this->gi1->id])
            ->assertStatus(422)->assertJsonValidationErrors('port_id');
    }

    public function test_scan_window_does_not_block_automation(): void
    {
        $token = $this->sensorToken();
        $this->target();
        ScanPolicy::create(['customer_id' => $this->customer->id, 'window_start' => now()->addHours(2)->format('H:i'), 'window_end' => now()->addHours(3)->format('H:i')]);
        $this->actingAs($this->technician())->postJson("/api/v1/devices/{$this->sw->id}/automation/changes", ['template' => 'no_shutdown_port', 'port_id' => $this->gi1->id, 'execute' => true])->assertCreated();
        app('auth')->forgetGuards();
        $this->withHeaders($this->sensor($token))->getJson('/api/sensor/v1/jobs/next?wait=0')->assertOk()->assertJsonPath('data.type', 'automation');
    }
}
