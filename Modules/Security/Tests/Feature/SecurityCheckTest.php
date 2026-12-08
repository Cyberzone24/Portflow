<?php

namespace Modules\Security\Tests\Feature;

use App\Support\Ip;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Network\Events\NetworkObserved;
use Modules\Network\Models\Connection;
use Modules\Network\Models\Device;
use Modules\Network\Models\DevicePortNode;
use Modules\Network\Models\IpRange;
use Modules\Network\Models\JournalEntry;
use Modules\Network\Models\Vlan;
use Modules\Network\Models\Wlan;
use Modules\Network\Tests\NetworkFixtures;
use Modules\Security\Models\Finding;
use Modules\Security\Services\CheckRunner;
use Tests\TestCase;

class SecurityCheckTest extends TestCase
{
    use NetworkFixtures, RefreshDatabase;

    private Vlan $office;

    private Vlan $guest;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildNetwork();
        $this->office = Vlan::create(['customer_id' => $this->customer->id, 'site_id' => $this->site->id, 'vid' => 10, 'name' => 'Office']);
        $this->guest = Vlan::create(['customer_id' => $this->customer->id, 'site_id' => $this->site->id, 'vid' => 30, 'name' => 'Gast']);
    }

    private function run_(): array
    {
        return app(CheckRunner::class)->run($this->customer)->stats;
    }

    private function findings(string $rule): Collection
    {
        return Finding::query()->where('rule', $rule)->orderBy('title')->get();
    }

    private function wlan(string $ssid, array $attrs = []): Wlan
    {
        return Wlan::create($attrs + ['customer_id' => $this->customer->id, 'site_id' => $this->site->id, 'ssid' => $ssid,
            'security' => 'wpa_personal', 'protocol' => 'wpa2', 'encryption' => 'ccmp', 'vlan_id' => $this->office->id]);
    }

    public function test_ip_helper(): void
    {
        $this->assertTrue(Ip::inCidr('10.0.10.50', '10.0.10.0/24'));
        $this->assertFalse(Ip::inCidr('10.0.11.1', '10.0.10.0/24'));
        $this->assertTrue(Ip::inCidr('10.0.10.130', '10.0.10.128/25'));
        $this->assertFalse(Ip::inCidr('10.0.10.127', '10.0.10.128/25'));
        $this->assertTrue(Ip::inCidr('2001:db8::5', '2001:db8::/32'));
        $this->assertFalse(Ip::inCidr('10.0.0.1', '2001:db8::/32'));
        $this->assertFalse(Ip::inCidr('kaputt', '10.0.0.0/8'));
        $this->assertTrue(Ip::cidrWithin('10.0.10.0/25', '10.0.0.0/16'));
        $this->assertSame(256, Ip::size('10.0.10.0/24'));
    }

    public function test_wlan_rules(): void
    {
        $this->wlan('Firma');                                                                     // ok
        $this->wlan('Alt', ['protocol' => 'wpa1', 'encryption' => 'tkip']);                      // schwach
        $this->wlan('Lager', ['security' => 'wep', 'protocol' => null, 'encryption' => null]);   // kritisch
        $this->wlan('Offen', ['security' => 'open', 'protocol' => null, 'encryption' => null]);  // hoch
        $this->wlan('Gast', ['security' => 'open', 'protocol' => null, 'encryption' => null, 'is_guest' => true, 'client_isolation' => false, 'vlan_id' => $this->guest->id]);
        $this->wlan('Gast2', ['is_guest' => true, 'client_isolation' => true]);                   // gleiches VLAN wie Firma
        $this->wlan('Aus', ['security' => 'open', 'protocol' => null, 'encryption' => null, 'enabled' => false]);

        $this->run_();

        $this->assertSame([['WLAN „Gast“ ist unverschlüsselt', 'low'], ['WLAN „Offen“ ist unverschlüsselt', 'high']],
            $this->findings('wlan.open')->map(fn ($f) => [$f->title, $f->severity])->all());
        $this->assertSame([['WLAN „Alt“: WPA (v1) zugelassen, TKIP', 'high'], ['WLAN „Lager“: WEP', 'critical']],
            $this->findings('wlan.weak_crypto')->map(fn ($f) => [$f->title, $f->severity])->all());
        $this->assertEqualsCanonicalizing(['Gast-WLAN „Gast“: keine Client-Isolation', 'Gast-WLAN „Gast2“: gleiches VLAN (10) wie ein Firmen-WLAN'],
            $this->findings('wlan.guest_isolation')->pluck('title')->all());
    }

    public function test_findings_are_reconciled_across_runs(): void
    {
        $wlan = $this->wlan('Offen', ['security' => 'open', 'protocol' => null, 'encryption' => null]);
        $stats = $this->run_();
        $this->assertSame([1, 1], [$stats['findings'], $stats['new']]);
        $finding = $this->findings('wlan.open')->first();
        $this->assertSame(['open', 'Wlan', $wlan->id, 'Offen'], [$finding->status, $finding->subject_type, $finding->subject_id, $finding->subject_label]);

        // Wiederholung: derselbe Befund, kein neuer
        $this->assertSame(0, $this->run_()['new']);
        $this->assertSame(1, Finding::count());

        // Behoben
        $wlan->update(['security' => 'wpa_personal', 'protocol' => 'wpa2', 'encryption' => 'ccmp']);
        $this->assertSame(1, $this->run_()['fixed']);
        $this->assertSame('fixed', $finding->refresh()->status);
        $this->assertNotNull($finding->fixed_at);

        // Wieder aufgetreten
        $wlan->update(['security' => 'open', 'protocol' => null, 'encryption' => null]);
        $this->assertSame(1, $this->run_()['reopened']);
        $this->assertSame(['open', null], [$finding->refresh()->status, $finding->fixed_at]);
    }

    public function test_accept_with_reason_and_expiry_and_rule_settings(): void
    {
        $this->wlan('Offen', ['security' => 'open', 'protocol' => null, 'encryption' => null]);
        $this->run_();
        $finding = Finding::firstOrFail();
        $tech = $this->technician();

        $this->actingAs($this->reader())->postJson("/api/v1/security/findings/{$finding->id}/accept", ['reason' => 'Hotspot'])->assertForbidden();
        $this->actingAs($tech)->postJson("/api/v1/security/findings/{$finding->id}/accept", [])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->actingAs($tech)->postJson("/api/v1/security/findings/{$finding->id}/accept", ['reason' => 'Captive Portal beim Kunden gewünscht', 'until' => now()->addDays(30)->toDateString()])
            ->assertOk()->assertJsonPath('data.status', 'accepted')->assertJsonPath('data.accepted_by', $tech->name);
        $this->assertSame(1, JournalEntry::query()->where('action', 'finding_accepted')->count());

        // Akzeptiert bleibt akzeptiert, auch wenn er weiter gefunden wird
        $this->run_();
        $this->assertSame('accepted', $finding->refresh()->status);
        $this->actingAs($tech)->getJson("/api/v1/customers/{$this->customer->id}/security/findings")->assertJsonCount(0, 'data');
        $this->actingAs($tech)->getJson("/api/v1/customers/{$this->customer->id}/security/findings?status=accepted")->assertJsonCount(1, 'data');

        // Ablauf: danach wieder offen
        $finding->update(['accepted_until' => now()->subDays(2)->toDateString()]);
        $this->assertSame(1, $this->run_()['acceptance_expired']);
        $this->assertSame('open', $finding->refresh()->status);

        // Regel abschalten: wird nicht ausgewertet und ausgeblendet
        $this->actingAs($tech)->patchJson("/api/v1/customers/{$this->customer->id}/security/rules/wlan.open", ['enabled' => false])->assertOk();
        $this->actingAs($tech)->getJson("/api/v1/customers/{$this->customer->id}/security/findings")->assertJsonCount(0, 'data');
        $summary = $this->actingAs($tech)->getJson("/api/v1/customers/{$this->customer->id}/security")->assertOk();
        $this->assertSame(0, $summary->json('data.open.high'));
        $this->assertFalse(collect($summary->json('data.rules'))->firstWhere('key', 'wlan.open')['enabled']);
        $this->actingAs($tech)->patchJson("/api/v1/customers/{$this->customer->id}/security/rules/gibtsnicht", ['enabled' => false])->assertNotFound();
        $this->actingAs($tech)->patchJson("/api/v1/customers/{$this->customer->id}/security/rules/client.unknown", ['options' => ['max_age_hours' => 'viel']])->assertUnprocessable();
    }

    public function test_unused_ports_unknown_clients_and_management_network(): void
    {
        $now = now();
        // Switch: Port 1 verbunden, Port 2 mit Link, Port 3–4 ungenutzt aber aktiv, Port 5 abgeschaltet
        foreach (['Port 1' => ['up', 'down'], 'Port 2' => ['up', 'up'], 'Port 3' => ['up', 'down'], 'Port 4' => ['up', 'down'], 'Port 5' => ['down', 'down']] as $name => [$admin, $oper]) {
            $this->port($this->switch, $name)->update(['admin_status' => $admin, 'oper_status' => $oper, 'observed_at' => $now]);
        }
        Connection::create(['customer_id' => $this->customer->id, 'port_a_id' => $this->port($this->switch, 'Port 1')->id, 'port_b_id' => $this->port($this->patchpanel, '1.4/G.13')->id]);
        $this->switch->update(['mgmt_ip' => '10.0.0.2', 'model' => 'USW24P', 'manufacturer' => 'Ubiquiti', 'firmware' => '7.1.66']);
        // Gleiches Modell bei einem anderen Kunden mit neuerer Firmware
        Device::factory()->type('switch')->create(['model' => 'USW24P', 'manufacturer' => 'Ubiquiti', 'firmware' => '7.1.68.1234']);

        IpRange::create(['customer_id' => $this->customer->id, 'cidr' => '10.0.0.0/24', 'name' => 'LAN']);
        IpRange::create(['customer_id' => $this->customer->id, 'cidr' => '10.0.30.0/24', 'vlan_id' => $this->guest->id]);
        $this->wlan('Gast', ['is_guest' => true, 'client_isolation' => true, 'vlan_id' => $this->guest->id]);

        $port2 = $this->port($this->switch, 'Port 2');
        $node = fn (string $mac, ?string $ip, ?int $vlan, $seen = null) => DevicePortNode::create(['device_port_id' => $port2->id, 'mac_address' => $mac, 'ip' => $ip,
            'vlan' => $vlan, 'source' => 'unifi', 'first_seen_at' => $now, 'last_seen_at' => $seen ?? $now]);
        $node('DE:AD:BE:EF:00:01', '10.0.0.50', 1);                    // unbekannt, im Management-Netz
        $node('DE:AD:BE:EF:00:02', '10.0.0.51', 1);                    // im Cybertools-Inventar
        $node('DE:AD:BE:EF:00:03', '10.0.30.7', 30);                   // Gast-VLAN
        $node('DE:AD:BE:EF:00:04', null, 1, $now->copy()->subDays(5)); // zu alt
        $node('aa:bb:cc:00:00:01', '10.0.0.2', 1);                     // der Switch selbst
        DB::table('cybertools_devices')->insert(['id' => 77, 'customer_id' => $this->customer->id, 'model' => 'PC-01']);
        DB::table('cybertools_device_macs')->insert(['cybertools_device_id' => 77, 'mac' => 'DE:AD:BE:EF:00:02']);

        $this->run_();

        $unused = $this->findings('port.unused_active')->sole();
        $this->assertSame(['SW-CORE-01: 2 ungenutzte Ports aktiv', ['Port 3', 'Port 4']], [$unused->title, array_column($unused->data['ports'], 'name')]);

        $this->assertSame(['DE:AD:BE:EF:00:01'], $this->findings('client.unknown')->pluck('fingerprint')->all());

        $mgmt = $this->findings('network.mgmt_shared')->sole();
        $this->assertSame('Management im Client-Netz „LAN“ (10.0.0.0/24)', $mgmt->title);
        $this->assertSame(2, $mgmt->data['clients']);

        $fw = $this->findings('device.firmware_behind')->sole();
        $this->assertSame(['SW-CORE-01: Firmware 7.1.66 veraltet', '7.1.68.1234'], [$fw->title, $fw->data['newest']]);

        // Liste mit Link zum Gerät, Leser darf lesen aber nicht prüfen
        $reader = $this->reader();
        $this->customer->users()->attach($reader);
        $list = $this->actingAs($reader)->getJson("/api/v1/customers/{$this->customer->id}/security/findings")->assertOk();
        $this->assertSame('medium', $list->json('data.0.severity'));
        $unknown = collect($list->json('data'))->firstWhere('rule', 'client.unknown');
        $this->assertSame(['type' => 'device', 'id' => $this->switch->id, 'port' => $port2->id], $unknown['link']);
        $this->actingAs($reader)->postJson("/api/v1/customers/{$this->customer->id}/security/check")->assertForbidden();
        $this->actingAs($this->technician())->postJson("/api/v1/customers/{$this->customer->id}/security/check")->assertOk()->assertJsonPath('data.stats.new', 0);
    }

    public function test_command_and_sync_trigger(): void
    {
        $this->wlan('Offen', ['security' => 'open', 'protocol' => null, 'encryption' => null]);
        $this->artisan('security:check', ['customer' => $this->customer->customer_number])->assertSuccessful();
        $this->artisan('security:check', ['customer' => 'gibtsnicht'])->assertFailed();
        $this->assertSame(1, Finding::count());

        NetworkObserved::dispatch($this->customer->id, 'unifi');
        $this->assertSame(2, DB::table('security_check_runs')->count());
        $this->assertSame('sync', DB::table('security_check_runs')->latest('id')->value('trigger'));
    }
}
