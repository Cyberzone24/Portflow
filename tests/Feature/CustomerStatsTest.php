<?php

namespace Tests\Feature;

use App\Models\CustomerStat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Customers\Models\Customer;
use Modules\Network\Models\Connection;
use Modules\Network\Models\Device;
use Modules\Network\Models\DevicePortNode;
use Modules\Network\Tests\NetworkFixtures;
use Modules\Security\Models\Finding;
use Tests\TestCase;

class CustomerStatsTest extends TestCase
{
    use NetworkFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildNetwork();
    }

    private function finding(string $severity, string $status = 'open', string $source = 'check'): void
    {
        Finding::query()->create([
            'customer_id' => $this->customer->id, 'source' => $source, 'rule' => 'test', 'rule_version' => 1,
            'fingerprint' => fake()->uuid(), 'severity' => $severity, 'title' => 'Test', 'status' => $status,
            'first_seen_at' => now(), 'last_seen_at' => now(),
        ]);
    }

    public function test_dashboard_counts_ports_chain_findings_and_clients(): void
    {
        // Switch: 8 Ports, davon 3 beobachtet (2 aktiv, 1 lange still), 1 dokumentiert verbunden
        $sw = $this->switch;
        $this->port($sw, 'Port 1')->update(['oper_status' => 'up', 'observed_at' => now(), 'last_active_on' => today()]);
        $this->port($sw, 'Port 2')->update(['oper_status' => 'up', 'observed_at' => now(), 'last_active_on' => today()]);
        $this->port($sw, 'Port 3')->update(['oper_status' => 'down', 'observed_at' => now(), 'last_active_on' => today()->subDays(60)]);
        Connection::factory()->between($this->port($this->patchpanel, '1.4/G.13'), $this->port($sw, 'Port 1'))->create();
        DevicePortNode::query()->create(['device_port_id' => $this->port($sw, 'Port 2')->id, 'mac_address' => 'DE:AD:BE:EF:00:01',
            'source' => 'snmp', 'first_seen_at' => now(), 'last_seen_at' => now()]);
        DevicePortNode::query()->create(['device_port_id' => $this->port($sw, 'Port 1')->id, 'mac_address' => 'DE:AD:BE:EF:00:02',
            'source' => 'snmp', 'first_seen_at' => now()->subDays(3), 'last_seen_at' => now()->subDays(3)]);
        $this->finding('high');
        $this->finding('critical', source: 'scan');
        $this->finding('low');
        $this->finding('high', 'fixed');

        // Fremder Kunde zählt nicht mit
        $other = Customer::factory()->create();
        Device::factory()->type('switch')->withPorts(['Port 1'])->create(['customer_id' => $other->id]);

        $this->actingAs($this->admin());
        $res = $this->getJson("/api/v1/customers/{$this->customer->id}/stats")->assertOk();

        $res->assertJsonPath('data.devices.total', 2)
            ->assertJsonPath('data.ports.total', 8)
            ->assertJsonPath('data.ports.observed', 3)
            ->assertJsonPath('data.ports.active', 2)
            ->assertJsonPath('data.ports.documented', 1)
            ->assertJsonPath('data.ports.free', 1)
            ->assertJsonPath('data.ports.utilization', 66.7)
            ->assertJsonPath('data.ports.per_device.0.name', 'SW-CORE-01')
            ->assertJsonPath('data.findings.open', 3)
            ->assertJsonPath('data.findings.by_severity.critical', 1)
            ->assertJsonPath('data.findings.by_source.scan', 1)
            ->assertJsonPath('data.clients.last_24h', 1)
            ->assertJsonPath('data.clients.last_7d', 2)
            ->assertJsonPath('data.series.findings_high', 2)
            ->assertJsonPath('history.0.day', today()->toDateString());
        $res->assertJsonPath('data.chain', ['complete' => 0, 'partial' => 1, 'unlinked' => 0, 'total' => 1]);
        $this->assertCount(1, $res->json('history'));
        $this->assertSame(0, CustomerStat::count(), 'Abfrage speichert nichts');

        // Leser ohne Kundenzugriff
        $this->actingAs($this->reader());
        $this->getJson("/api/v1/customers/{$this->customer->id}/stats")->assertForbidden();
    }

    public function test_daily_snapshot_builds_history_and_is_cleaned_up(): void
    {
        CustomerStat::query()->create(['customer_id' => $this->customer->id, 'day' => today()->subDays(10), 'metrics' => ['devices' => 1]]);
        CustomerStat::query()->create(['customer_id' => $this->customer->id, 'day' => today()->subDays(800), 'metrics' => ['devices' => 0]]);

        $this->artisan('portflow:stats')->assertSuccessful();
        $this->artisan('portflow:stats')->assertSuccessful(); // gleicher Tag: überschreiben, nicht doppeln
        $this->assertSame(3, CustomerStat::count());
        $this->assertSame(2, CustomerStat::query()->whereDate('day', today())->first()->metrics['devices']);

        $this->actingAs($this->admin());
        $history = $this->getJson("/api/v1/customers/{$this->customer->id}/stats?days=30")->assertOk()->json('history');
        $this->assertSame([today()->subDays(10)->toDateString(), today()->toDateString()], array_column($history, 'day'));
        $this->getJson("/api/v1/customers/{$this->customer->id}/stats?days=3")->assertUnprocessable();

        $this->artisan('portflow:cleanup')->assertSuccessful();
        $this->assertSame(2, CustomerStat::count());
    }
}
