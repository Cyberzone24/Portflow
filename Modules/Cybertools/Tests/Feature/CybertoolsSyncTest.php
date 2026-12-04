<?php

namespace Modules\Cybertools\Tests\Feature;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Modules\Customers\Models\Customer;
use Modules\Customers\Models\Site;
use Modules\Cybertools\Jobs\SyncCybertools;
use Modules\Cybertools\Models\CybertoolsContract;
use Modules\Cybertools\Models\CybertoolsDevice;
use Modules\Cybertools\Models\SyncState;
use Modules\Cybertools\Services\CybertoolsSync;
use Tests\TestCase;

/** Abgleich gegen die Token-API von Cybertools (Antworten wie in docs/API.md von Cybertools) */
class CybertoolsSyncTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://tools.example.test';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'cybertools.enabled' => true,
            'cybertools.url' => self::URL,
            'cybertools.token' => 'test-token',
            'cybertools.retry_sleep_ms' => [0, 0, 0],
        ]);
    }

    private function customer(int $id, string $number, array $overrides = []): array
    {
        return array_replace_recursive([
            'id' => $id, 'customer_number' => $number, 'name' => "Kunde {$number}", 'active' => true,
            'email' => "info{$id}@example.com", 'phone' => '0123', 'website' => null, 'role' => 'customer',
            'address' => ['company' => null, 'street' => 'Hauptstr. 1', 'addition' => null, 'zip_code' => '12345',
                'city' => 'Musterstadt', 'country' => 'DE', 'lat' => 50.1, 'lng' => 8.6],
            'delivery_address' => null, 'url' => self::URL."/customer/{$id}",
            'updated_at' => '2026-12-04T10:00:00+00:00', 'deleted_at' => null,
        ], $overrides);
    }

    private function contract(int $id, int $customerId, array $features, array $overrides = []): array
    {
        return array_replace([
            'id' => $id, 'customer' => ['id' => $customerId, 'customer_number' => null], 'contract_number' => "V-{$id}",
            'name' => 'Wartung', 'kind' => 'service', 'status' => 'active', 'active_today' => true,
            'starts_on' => '2026-01-01', 'ends_on' => null, 'features' => $features, 'sla' => null,
            'updated_at' => '2026-12-04T10:00:00+00:00', 'deleted_at' => null,
        ], $overrides);
    }

    private function device(int $id, ?int $customerId, array $macs, array $overrides = []): array
    {
        return array_replace([
            'id' => $id, 'customer' => $customerId ? ['id' => $customerId, 'customer_number' => null] : null, 'status' => 'deployed',
            'category' => 'Switch', 'manufacturer' => 'Ubiquiti', 'model' => 'USW-Pro-24-PoE', 'serial_number' => "SN{$id}",
            'asset_tag' => null, 'mac_addresses' => $macs, 'purchase_date' => '2025-03-01', 'deploy_date' => '2025-03-10',
            'manufacturer_warranty_until' => '2028-03-01', 'warranty_until' => '2027-03-01',
            'url' => self::URL."/inventory?asset={$id}", 'updated_at' => '2026-12-04T10:00:00+00:00', 'deleted_at' => null,
        ], $overrides);
    }

    private function page(array $data, string $serverTime = '2026-12-04T12:00:00+00:00', ?int $next = null): array
    {
        return ['data' => $data, 'meta' => ['page' => 1, 'per_page' => 200, 'total' => count($data), 'last_page' => 1, 'next_page' => $next, 'server_time' => $serverTime]];
    }

    /** Standard-Fake: Listen je Ressource, Doku-Links werden angenommen */
    private function fakeApi(array $customers = [], array $contracts = [], array $devices = [], string $serverTime = '2026-12-04T12:00:00+00:00'): void
    {
        $this->resetHttp();
        Http::fake([
            self::URL.'/api/v1/customers*' => Http::response($this->page($customers, $serverTime)),
            self::URL.'/api/v1/contracts*' => Http::response($this->page($contracts, $serverTime)),
            self::URL.'/api/v1/devices*' => Http::response($this->page($devices, $serverTime)),
            self::URL.'/api/v1/documentation-links' => Http::response(['data' => []], 201),
        ]);
    }

    /** Neue Antworten je Lauf: Http::fake() hängt sonst nur an die alten an */
    private function resetHttp(): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
    }

    private function sync(bool $full = false): array
    {
        return app(CybertoolsSync::class)->run($full);
    }

    public function test_first_run_imports_customers_with_primary_site_and_skips_suppliers(): void
    {
        $this->fakeApi([
            $this->customer(12, '10012'),
            $this->customer(13, '70001', ['role' => 'supplier']),
        ]);

        $result = $this->sync();

        $this->assertTrue($result['customers']['ok']);
        $this->assertSame(1, $result['customers']['stats']['created']);
        $this->assertSame(1, $result['customers']['stats']['skipped']);
        $customer = Customer::query()->where('cybertools_id', 12)->firstOrFail();
        $this->assertSame('10012', $customer->customer_number);
        $this->assertSame(Customer::SOURCE_CYBERTOOLS, $customer->source);
        $this->assertSame(self::URL.'/customer/12', $customer->cybertools_url);
        $site = $customer->primarySite;
        $this->assertSame('Hauptstr. 1', $site->street);
        $this->assertSame(Site::SOURCE_CUSTOMER_ADDRESS, $site->source);
        $this->assertSame(50.1, $site->lat);
        $this->assertNull(Customer::query()->where('cybertools_id', 13)->first());

        // Token mitgeschickt, erster Lauf ohne updated_since, aber mit Tombstones
        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), self::URL.'/api/v1/customers')
            && $r->hasHeader('Authorization', 'Bearer test-token')
            && ! isset($r->data()['updated_since'])
            && ($r->data()['include_deleted'] ?? null) == 1);
    }

    public function test_cursor_is_the_server_time_and_used_for_the_next_delta(): void
    {
        $this->fakeApi([$this->customer(12, '10012')], serverTime: '2026-12-04T12:00:00+00:00');
        $this->sync();
        $this->assertSame('2026-12-04T12:00:00+00:00', SyncState::find('cybertools.customers')->cursor);

        $this->fakeApi([], serverTime: '2026-12-04T12:15:00+00:00');
        $this->sync();

        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), self::URL.'/api/v1/customers')
            && ($r->data()['updated_since'] ?? null) === '2026-12-04T12:00:00+00:00');
        $this->assertSame('2026-12-04T12:15:00+00:00', SyncState::find('cybertools.customers')->cursor);
    }

    public function test_full_run_ignores_the_cursor(): void
    {
        SyncState::for('cybertools.customers')->fill(['cursor' => '2026-12-01T00:00:00+00:00'])->save();
        $this->fakeApi();

        $this->sync(full: true);

        Http::assertNotSent(fn (Request $r) => isset($r->data()['updated_since']));
    }

    public function test_all_pages_are_fetched(): void
    {
        Http::fake([
            self::URL.'/api/v1/customers?*&page=2&*' => Http::response($this->page([$this->customer(2, '10002')], '2026-12-04T12:00:05+00:00')),
            self::URL.'/api/v1/customers*' => Http::response($this->page([$this->customer(1, '10001')], '2026-12-04T12:00:00+00:00', next: 2)),
            self::URL.'/api/v1/*' => Http::response($this->page([])),
        ]);

        $this->sync();

        $this->assertSame(2, Customer::count());
        // Zeitpunkt der ersten Seite zählt
        $this->assertSame('2026-12-04T12:00:00+00:00', SyncState::find('cybertools.customers')->cursor);
    }

    public function test_deleted_customer_is_archived_not_deleted_and_comes_back(): void
    {
        $this->fakeApi([$this->customer(12, '10012')]);
        $this->sync();

        $this->fakeApi([$this->customer(12, '10012', ['deleted_at' => '2026-12-04T13:00:00+00:00'])]);
        $result = $this->sync();
        $this->assertSame(1, $result['customers']['stats']['archived']);
        $customer = Customer::query()->where('cybertools_id', 12)->firstOrFail();
        $this->assertNotNull($customer->archived_at);
        $this->assertSame(1, $customer->sites()->count());

        $this->fakeApi([$this->customer(12, '10012')]);
        $this->sync();
        $this->assertNull($customer->fresh()->archived_at);
    }

    public function test_unknown_deleted_customer_is_ignored(): void
    {
        $this->fakeApi([$this->customer(99, '10099', ['deleted_at' => '2026-12-04T13:00:00+00:00'])]);
        $this->sync();

        $this->assertSame(0, Customer::count());
    }

    public function test_local_customer_with_same_number_is_adopted(): void
    {
        $local = Customer::factory()->create(['customer_number' => '10012', 'name' => 'Alter Name']);
        $this->fakeApi([$this->customer(12, '10012')]);

        $this->sync();

        $this->assertSame(1, Customer::count());
        $local->refresh();
        $this->assertSame(12, $local->cybertools_id);
        $this->assertSame('Kunde 10012', $local->name);
        $this->assertSame(Customer::SOURCE_CYBERTOOLS, $local->source);
    }

    public function test_contract_features_only_from_active_contracts(): void
    {
        $this->fakeApi(
            [$this->customer(12, '10012')],
            [
                $this->contract(1, 12, ['monitoring', 'network_documentation']),
                $this->contract(2, 12, ['vulnerability_scan'], ['status' => 'paused']),
                $this->contract(3, 12, ['network_scan'], ['ends_on' => now()->subDay()->toDateString()]),
                $this->contract(4, 12, ['backup'], ['starts_on' => now()->addMonth()->toDateString()]),
                $this->contract(5, 12, ['remote_support'], ['deleted_at' => '2026-12-04T09:00:00+00:00']),
            ],
        );

        $this->sync();

        $customer = Customer::query()->where('cybertools_id', 12)->firstOrFail();
        $this->assertSame(['monitoring', 'network_documentation'], $customer->features);
        $this->assertTrue($customer->hasFeature('monitoring'));
        $this->assertFalse($customer->hasFeature('vulnerability_scan'));
        $this->assertSame(5, CybertoolsContract::count());
    }

    public function test_features_expire_with_the_contract_without_remote_change(): void
    {
        $this->fakeApi([$this->customer(12, '10012')], [$this->contract(1, 12, ['network_scan'], ['ends_on' => now()->toDateString()])]);
        $this->sync();
        $this->assertSame(['network_scan'], Customer::first()->features);

        // nächster Tag, Cybertools meldet keine Änderung
        $this->travel(1)->days();
        $this->fakeApi();
        $this->sync();

        $this->assertSame([], Customer::first()->features);
    }

    public function test_contract_arriving_before_its_customer_is_linked_later(): void
    {
        // Kunde fehlt im ersten Lauf (z. B. Delta-Überschneidung), Vertrag schon da
        $this->fakeApi([], [$this->contract(1, 12, ['monitoring'])]);
        $this->sync();
        $this->assertNull(CybertoolsContract::find(1)->customer_id);

        $this->fakeApi([$this->customer(12, '10012')]);
        $this->sync();

        $customer = Customer::query()->where('cybertools_id', 12)->firstOrFail();
        $this->assertSame($customer->id, CybertoolsContract::find(1)->customer_id);
        $this->assertSame(['monitoring'], $customer->features);
    }

    public function test_devices_with_normalized_macs_can_be_found(): void
    {
        $this->fakeApi(
            [$this->customer(12, '10012')],
            devices: [
                $this->device(5, 12, ['aa:bb:cc:dd:ee:ff', 'AABB.CCDD.EE00']),
                $this->device(6, null, []),
                $this->device(7, 12, ['11:22:33:44:55:66'], ['deleted_at' => '2026-12-04T09:00:00+00:00']),
            ],
        );

        $this->sync();

        $device = CybertoolsDevice::query()->withMac('aabbccddeeff')->firstOrFail();
        $this->assertSame(5, $device->id);
        $this->assertSame(['AA:BB:CC:DD:EE:FF', 'AA:BB:CC:DD:EE:00'], $device->mac_addresses);
        $this->assertSame(Customer::first()->id, $device->customer_id);
        $this->assertSame('2027-03-01', $device->warranty_until->toDateString());
        $this->assertNull(CybertoolsDevice::find(6)->customer_id);
        // gelöschte Geräte sind nicht mehr per MAC auffindbar
        $this->assertNull(CybertoolsDevice::query()->withMac('11:22:33:44:55:66')->first());
    }

    public function test_documentation_links_are_pushed_once_per_customer(): void
    {
        $this->fakeApi([$this->customer(12, '10012')]);
        $this->sync();
        $customer = Customer::first();

        Http::assertSent(fn (Request $r) => $r->method() === 'PUT'
            && $r->url() === self::URL.'/api/v1/documentation-links'
            && $r['customer_id'] === 12
            && $r['external_key'] === 'customer-'.$customer->id
            && $r['url'] === 'https://portflow.test/customers/'.$customer->id);
        $this->assertNotNull($customer->documentation_link_pushed_at);

        $this->fakeApi();
        $this->sync();
        Http::assertNotSent(fn (Request $r) => $r->method() === 'PUT');
    }

    public function test_unauthorized_token_keeps_cursor_and_reports_error(): void
    {
        SyncState::for('cybertools.customers')->fill(['cursor' => '2026-12-01T00:00:00+00:00'])->save();
        Http::fake([self::URL.'/*' => Http::response(['message' => 'Unauthenticated.'], 401)]);

        $result = $this->sync();

        $this->assertFalse($result['customers']['ok']);
        $this->assertStringContainsString('401', $result['customers']['error']);
        $state = SyncState::find('cybertools.customers');
        $this->assertSame('2026-12-01T00:00:00+00:00', $state->cursor);
        $this->assertStringContainsString('Token', $state->last_error);
        // 401 wird nicht wiederholt
        Http::assertSentCount(3);
    }

    public function test_server_errors_are_retried(): void
    {
        Http::fakeSequence(self::URL.'/api/v1/customers*')
            ->push(['message' => 'down'], 503)
            ->push($this->page([$this->customer(12, '10012')]));
        Http::fake([self::URL.'/api/v1/*' => Http::response($this->page([]))]);

        $result = $this->sync();

        $this->assertTrue($result['customers']['ok']);
        $this->assertSame(1, Customer::count());
    }

    public function test_a_broken_item_does_not_stop_the_run_but_holds_the_cursor(): void
    {
        // Kundennummer 10013 gehört schon einem anderen Cybertools-Kunden → Eindeutigkeit verletzt
        Customer::factory()->fromCybertools(99)->create(['customer_number' => '10013']);
        $this->fakeApi([
            $this->customer(12, '10012'),
            $this->customer(14, '10013'),
        ]);

        $result = $this->sync();

        $this->assertFalse($result['customers']['ok']);
        $this->assertSame(1, $result['customers']['stats']['created']);
        $this->assertSame(1, $result['customers']['stats']['errors']);
        $this->assertNull(SyncState::find('cybertools.customers')->cursor);
    }

    public function test_command_and_endpoints(): void
    {
        $this->fakeApi([$this->customer(12, '10012')]);
        $this->artisan('cybertools:sync')->assertSuccessful();
        $this->assertSame(1, Customer::count());

        $this->actingAs($this->technician())->getJson('/api/v1/integrations/cybertools')->assertForbidden();
        $this->actingAs($this->admin())->getJson('/api/v1/integrations/cybertools')->assertOk()
            ->assertJsonPath('data.enabled', true)
            ->assertJsonPath('data.customers', 1)
            ->assertJsonPath('data.resources.0.cursor', '2026-12-04T12:00:00+00:00');

        Queue::fake();
        $this->postJson('/api/v1/integrations/cybertools/sync', ['full' => true])->assertAccepted();
        Queue::assertPushed(SyncCybertools::class, fn ($job) => $job->full === true);
    }

    public function test_command_refuses_without_configuration(): void
    {
        config(['cybertools.enabled' => false]);

        $this->artisan('cybertools:sync')->assertFailed();
    }

    public function test_sync_is_scheduled_when_enabled(): void
    {
        $events = collect(app(Schedule::class)->events());

        $this->assertTrue($events->contains(fn ($e) => $e->description === 'cybertools-sync'));
    }
}
