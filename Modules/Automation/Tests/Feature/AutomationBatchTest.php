<?php

namespace Modules\Automation\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Automation\Models\AutomationBatch;
use Modules\Automation\Models\AutomationChange;
use Modules\Automation\Models\AutomationTarget;
use Modules\Automation\Services\AutomationBatches;
use Modules\Customers\Models\Customer;
use Modules\Network\Models\Device;
use Modules\Network\Tests\NetworkFixtures;
use Modules\Sensors\Models\SensorJob;
use Tests\TestCase;

class AutomationBatchTest extends TestCase
{
    use NetworkFixtures, RefreshDatabase;

    private Device $a;

    private Device $b;

    private Device $c;

    protected function setUp(): void
    {
        parent::setUp();
        config(['sensors.poll_wait_seconds' => 0]);
        $this->buildNetwork(Customer::factory()->create());
        $this->a = Device::factory()->in($this->rack)->type('switch')->withPorts(['GE0/0/1', 'GE0/0/24'])->create(['name' => 'SW-A', 'mgmt_ip' => '10.0.0.11']);
        $this->b = Device::factory()->in($this->rack)->type('switch')->withPorts(['Gi1/0/1', 'Gi1/0/48'])->create(['name' => 'SW-B', 'mgmt_ip' => '10.0.0.12']);
        $this->c = Device::factory()->in($this->rack)->type('switch')->withPorts(['1'])->create(['name' => 'SW-C', 'mgmt_ip' => '10.0.0.13']);
        foreach ([[$this->a, 'huawei_access_no_commit'], [$this->b, 'cisco_ios']] as [$device, $profile]) {
            AutomationTarget::create(['customer_id' => $this->customer->id, 'device_id' => $device->id, 'profile' => $profile, 'username' => 'pf', 'password' => 'Ssh-Geheim-1']);
        }
        $this->port($this->a, 'GE0/0/24')->vlans()->create(['vlan' => 10, 'tagged' => true, 'is_expected' => false]);
    }

    private function sensorToken(): string
    {
        $res = $this->actingAs($this->technician())->postJson("/api/v1/customers/{$this->customer->id}/sensors", ['name' => 'Sensor', 'site_id' => $this->site->id])->assertCreated();
        $token = $this->postJson('/api/sensor/v1/enroll', ['token' => $res->json('data.enrollment_token'), 'capabilities' => ['automation']])->assertCreated()->json('data.token');
        app('auth')->forgetGuards();

        return $token;
    }

    /** VLAN 30 anlegen und auf den Uplinks erlauben */
    private function steps(bool $withC = false): array
    {
        return [
            ['template' => 'create_vlan', 'variables' => ['vlan_id' => '30', 'name' => 'Kameras'], 'targets' => array_values(array_filter([
                ['device_id' => $this->a->id], ['device_id' => $this->b->id], $withC ? ['device_id' => $this->c->id] : null,
            ]))],
            ['template' => 'add_trunk_vlans', 'variables' => ['vlans' => '30'], 'targets' => [
                ['device_id' => $this->a->id, 'port_ids' => [$this->port($this->a, 'GE0/0/24')->id]],
                ['device_id' => $this->b->id, 'port_ids' => [$this->port($this->b, 'Gi1/0/48')->id]],
            ]],
        ];
    }

    /** Nächsten Job abholen und mit den Status je Änderung beantworten */
    private function answer(string $token, array $statusById = [], string $jobStatus = 'done'): array
    {
        $job = $this->withHeaders(['Authorization' => "Bearer {$token}"])->getJson('/api/sensor/v1/jobs/next?wait=0')->assertOk()->json('data');
        $this->assertNotNull($job, 'Kein Job beim Sensor');
        $changes = collect($job['params']['changes'])->map(fn ($c) => ['id' => $c['id'], 'status' => $statusById[$c['id']] ?? 'done',
            'commands' => array_map(fn ($cmd) => ['command' => $cmd, 'status' => ($statusById[$c['id']] ?? 'done') === 'failed' ? 'error' : 'ok', 'output' => ''], $c['commands'])])->all();
        $body = $jobStatus === 'done' ? ['status' => 'done', 'result' => ['ok' => true, 'saved' => true, 'changes' => $changes]] : ['status' => 'failed', 'error' => 'Verbindung abgelehnt'];
        $this->withHeaders(['Authorization' => "Bearer {$token}"])->postJson("/api/sensor/v1/jobs/{$job['id']}/result", $body)->assertOk();

        return $job;
    }

    public function test_preview_renders_per_device_and_reports_errors(): void
    {
        $url = "/api/v1/customers/{$this->customer->id}/automation/batches";
        $plan = $this->actingAs($this->technician())->postJson("{$url}/preview", ['steps' => $this->steps(true)])->assertOk()->json('data');

        $this->assertSame(1, $plan['errors']); // SW-C ohne SSH-Zugang
        $this->assertSame(4, $plan['changes']);
        [$a, $b, $c] = $plan['devices'];
        $this->assertSame('SW-A', $a['device']['name']);
        $this->assertSame(['vlan 30', 'name Kameras', 'quit'], $a['items'][0]['commands']);
        $this->assertSame(['interface GE0/0/24', 'port trunk allow-pass vlan 30', 'quit'], $a['items'][1]['commands']);
        $this->assertSame(['interface Gi1/0/48', 'switchport trunk allowed vlan add 30', 'exit'], $b['items'][1]['commands']);
        // Eine Sitzung je Gerät mit allen Schritten in Reihenfolge
        $this->assertSame(['screen-length 0 temporary', 'system-view', 'vlan 30', 'name Kameras', 'quit', 'interface GE0/0/24', 'port trunk allow-pass vlan 30', 'quit', 'return', 'save'], $a['session']);
        $this->assertStringContainsString('kein SSH-Zugang', $c['error']);

        // Ungültige Werte und fremde Ports landen als Fehler in der Vorschau
        $bad = $this->steps();
        $bad[0]['variables']['name'] = 'Kameras; reload';
        $bad[1]['targets'][0]['port_ids'] = [$this->port($this->b, 'Gi1/0/1')->id];
        $plan = $this->actingAs($this->technician())->postJson("{$url}/preview", ['steps' => $bad])->assertOk()->json('data');
        $this->assertSame(3, $plan['errors']);

        // Mit Fehlern lässt sich kein Rollout anlegen
        $this->actingAs($this->technician())->postJson($url, ['name' => 'VLAN 30', 'steps' => $this->steps(true)])->assertStatus(422);
        $this->assertSame(0, AutomationChange::count());

        // Lesen ja, planen nein
        $reader = $this->reader();
        $reader->customers()->attach($this->customer);
        $this->actingAs($reader)->getJson($url)->assertOk();
        $this->actingAs($reader)->getJson("/api/v1/customers/{$this->customer->id}/automation/devices")->assertOk()->assertJsonPath('can.execute', false);
        $this->actingAs($reader)->postJson("{$url}/preview", ['steps' => $this->steps()])->assertForbidden();
        $this->actingAs($reader)->postJson($url, ['name' => 'x', 'steps' => $this->steps()])->assertForbidden();
    }

    public function test_devices_list_marks_trunks_and_profiles(): void
    {
        $data = $this->actingAs($this->technician())->getJson("/api/v1/customers/{$this->customer->id}/automation/devices")->assertOk()->json();
        $this->assertSame(['SW-A', 'SW-B'], array_column($data['data'], 'name'));
        $ports = collect($data['data'][0]['ports'])->keyBy('name');
        $this->assertTrue($ports['GE0/0/24']['trunk']);
        $this->assertFalse($ports['GE0/0/1']['trunk']);
        $this->assertSame('device', $data['templates']['create_vlan']['scope']);
    }

    public function test_rollout_runs_device_by_device(): void
    {
        $token = $this->sensorToken();
        $tech = $this->technician();
        $id = $this->actingAs($tech)->postJson("/api/v1/customers/{$this->customer->id}/automation/batches", ['name' => 'VLAN 30', 'steps' => $this->steps(), 'start' => true])
            ->assertCreated()->assertJsonPath('data.status', 'running')->json('data.id');
        app('auth')->forgetGuards();

        // Nur das erste Gerät ist beim Sensor, mit beiden Schritten in einer Sitzung
        $this->assertSame(1, SensorJob::where('type', 'automation')->count());
        $job = $this->answer($token);
        $this->assertSame('SW-A', $job['params']['device']);
        $this->assertSame([['vlan 30', 'name Kameras', 'quit'], ['interface GE0/0/24', 'port trunk allow-pass vlan 30', 'quit']], array_column($job['params']['changes'], 'commands'));
        $this->assertSame('running', AutomationBatch::find($id)->status);

        // Danach automatisch das nächste Gerät
        $job = $this->answer($token);
        $this->assertSame('SW-B', $job['params']['device']);
        $batch = AutomationBatch::find($id);
        $this->assertSame('done', $batch->status);
        $this->assertNotNull($batch->finished_at);

        $show = $this->actingAs($tech)->getJson("/api/v1/automation-batches/{$id}")->assertOk()->json('data');
        $this->assertSame(['done', 'done'], array_column($show['devices'], 'status'));
        $this->assertSame(4, $show['summary']['changes']['done']);
        $this->assertSame(2, $show['summary']['devices_done']);
    }

    public function test_stop_on_error_halts_and_resume_continues(): void
    {
        $token = $this->sensorToken();
        $tech = $this->technician();
        $id = $this->actingAs($tech)->postJson("/api/v1/customers/{$this->customer->id}/automation/batches", ['name' => 'VLAN 30', 'steps' => $this->steps(), 'start' => true])
            ->assertCreated()->json('data.id');
        app('auth')->forgetGuards();

        $trunkA = AutomationChange::where('batch_id', $id)->where('template', 'add_trunk_vlans')->where('device_id', $this->a->id)->value('id');
        $this->answer($token, [$trunkA => 'failed']);
        $this->assertSame('stopped', AutomationBatch::find($id)->status);
        $this->assertSame(2, AutomationChange::where('batch_id', $id)->where('device_id', $this->b->id)->where('status', 'pending')->count());
        $this->assertSame(1, SensorJob::where('type', 'automation')->count());

        // Per-Gerät „Alle ausführen“ greift nicht auf Rollout-Änderungen zu
        $this->actingAs($tech)->postJson("/api/v1/devices/{$this->b->id}/automation/execute")->assertStatus(422);

        // Fortsetzen: nächstes Gerät, Fehler von SW-A bleiben stehen → mit Fehlern abgeschlossen
        $this->actingAs($tech)->postJson("/api/v1/automation-batches/{$id}/start")->assertStatus(202)->assertJsonPath('data.status', 'running');
        app('auth')->forgetGuards();
        $this->answer($token);
        $this->assertSame('partial', AutomationBatch::find($id)->status);
        $this->actingAs($tech)->postJson("/api/v1/automation-batches/{$id}/start")->assertStatus(422);
    }

    public function test_without_stop_on_error_failed_sessions_are_skipped(): void
    {
        $token = $this->sensorToken();
        $tech = $this->technician();
        $id = $this->actingAs($tech)->postJson("/api/v1/customers/{$this->customer->id}/automation/batches", ['name' => 'VLAN 30', 'steps' => $this->steps(), 'stop_on_error' => false, 'start' => true])
            ->assertCreated()->json('data.id');
        app('auth')->forgetGuards();

        $this->answer($token, [], 'failed'); // Verbindung zu SW-A scheitert
        $this->assertSame(['skipped'], AutomationChange::where('batch_id', $id)->where('device_id', $this->a->id)->pluck('status')->unique()->values()->all());
        $this->answer($token);
        $this->assertSame('partial', AutomationBatch::find($id)->status);

        // Erneut starten holt nur die nie ausgeführten Änderungen nach
        $this->actingAs($tech)->postJson("/api/v1/automation-batches/{$id}/start")->assertStatus(202);
        app('auth')->forgetGuards();
        $job = $this->answer($token);
        $this->assertSame('SW-A', $job['params']['device']);
        $this->assertSame('done', AutomationBatch::find($id)->status);
    }

    public function test_cancel_and_tick_recover_expired_jobs(): void
    {
        $this->sensorToken();
        $tech = $this->technician();
        $id = $this->actingAs($tech)->postJson("/api/v1/customers/{$this->customer->id}/automation/batches", ['name' => 'VLAN 30', 'steps' => $this->steps(), 'start' => true])
            ->assertCreated()->json('data.id');

        // Job verfällt ohne Ergebnis → Halt (stop_on_error), Änderungen bleiben vorgemerkt
        SensorJob::where('type', 'automation')->update(['status' => 'expired', 'error' => 'Sensor nicht erreichbar']);
        app(AutomationBatches::class)->tick();
        $batch = AutomationBatch::find($id);
        $this->assertSame('stopped', $batch->status);
        $this->assertSame(4, AutomationChange::where('batch_id', $id)->where('status', 'pending')->count());

        $this->actingAs($tech)->postJson("/api/v1/automation-batches/{$id}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
        $this->assertSame(4, AutomationChange::where('batch_id', $id)->where('status', 'cancelled')->count());
        $this->actingAs($tech)->postJson("/api/v1/automation-batches/{$id}/cancel")->assertStatus(422);
    }
}
