<?php

namespace Modules\Notifications\Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Modules\Customers\Models\Customer;
use Modules\Network\Events\NetworkObserved;
use Modules\Network\Tests\NetworkFixtures;
use Modules\Notifications\Models\NotificationPreference;
use Modules\Notifications\Notifications\PortflowAlert;
use Modules\Notifications\Services\DailySummary;
use Modules\Notifications\Services\Notifier;
use Modules\Notifications\Services\Watcher;
use Modules\Notifications\Support\Alert;
use Modules\Security\Models\Finding;
use Modules\Snmp\Models\SnmpTarget;
use Tests\TestCase;

class NotificationsTest extends TestCase
{
    use NetworkFixtures, RefreshDatabase;

    private User $tech;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildNetwork(Customer::factory()->create(['name' => 'Kunde A']));
        $this->tech = $this->technician(['email' => 'tech@example.test']);
    }

    private function prefs(User $user, array $attrs): void
    {
        NotificationPreference::query()->updateOrCreate(['user_id' => $user->id], $attrs + ['level' => 'minimal']);
    }

    private function finding(string $severity, string $title = 'Offenes WLAN'): Finding
    {
        return Finding::create(['customer_id' => $this->customer->id, 'rule' => 'wlan.open', 'fingerprint' => uniqid(), 'severity' => $severity,
            'title' => $title, 'status' => 'open', 'first_seen_at' => now(), 'last_seen_at' => now()]);
    }

    public function test_recipients_respect_level_customer_access_filter_and_permission(): void
    {
        $reader = $this->reader();
        $assignedReader = $this->reader();
        $assignedReader->customers()->attach($this->customer);
        $inactive = $this->technician(['is_active' => false]);
        $off = $this->technician();
        $this->prefs($off, ['level' => 'off']);
        $filtered = $this->technician();
        $this->prefs($filtered, ['customer_ids' => [Customer::factory()->create()->id]]);
        $progress = $this->admin();
        $this->prefs($progress, ['level' => 'progress']);

        $n = app(Notifier::class);
        $ids = fn (Alert $a) => $n->recipients($a)->pluck('id')->sort()->values()->all();
        $customerAlert = new Alert('x', 'minimal', 'T', customerId: $this->customer->id);
        $this->assertSame(collect([$this->tech->id, $assignedReader->id, $progress->id])->sort()->values()->all(), $ids($customerAlert));
        $this->assertNotContains($reader->id, $ids($customerAlert));
        $this->assertNotContains($inactive->id, $ids($customerAlert));

        // „progress“-Ereignis nur an Benutzer mit Stufe progress/all
        $this->assertSame([$progress->id], $ids(new Alert('x', 'progress', 'T', customerId: $this->customer->id)));
        // Kundenübergreifend mit Recht: nur Administratoren (integrations.manage)
        $this->assertSame([$progress->id], $ids(new Alert('x', 'minimal', 'T', permission: 'integrations.manage')));
    }

    public function test_debounce_suppresses_repeats(): void
    {
        Notification::fake();
        $n = app(Notifier::class);
        $this->assertSame(1, $n->send(new Alert('x', 'minimal', 'T', customerId: $this->customer->id, dedupeKey: 'k1')));
        $this->assertSame(0, $n->send(new Alert('x', 'minimal', 'T', customerId: $this->customer->id, dedupeKey: 'k1')));
        $this->travel(61)->minutes();
        $this->assertSame(1, $n->send(new Alert('x', 'minimal', 'T', customerId: $this->customer->id, dedupeKey: 'k1')));
    }

    public function test_new_critical_findings_are_notified_once_after_baseline(): void
    {
        Notification::fake();
        $w = app(Watcher::class);
        $this->finding('critical', 'Altlast');
        $this->assertSame(0, $w->findings()); // erster Lauf: nur Stand merken
        $this->travel(5)->minutes();
        $this->finding('critical', 'Telnet offen');
        $this->finding('high', 'SNMP public');
        $this->finding('low', 'Unwichtig');
        $this->assertSame(1, $w->findings());
        Notification::assertSentTo($this->tech, PortflowAlert::class, function (PortflowAlert $n, array $channels) {
            return $n->alert['title'] === '2 neue Befunde (1 kritisch, 1 hoch)' && ! str_contains(implode(' ', $n->alert['lines']), 'Altlast')
                && in_array('mail', $channels, true) && in_array('database', $channels, true);
        });
        $this->travel(5)->minutes();
        $this->assertSame(0, $w->findings());
    }

    public function test_status_transitions_for_snmp(): void
    {
        Notification::fake();
        $this->prefs($this->tech, ['level' => 'all']);
        $target = SnmpTarget::create(['customer_id' => $this->customer->id, 'device_id' => $this->switch->id, 'version' => '2c', 'community' => 'c-123']);
        $target->forceFill(['last_poll_at' => now(), 'last_status' => 'ok'])->save();
        $w = app(Watcher::class);
        $this->assertSame(0, $w->statuses());
        $target->forceFill(['last_status' => 'failed', 'last_error' => 'Keine Antwort von 10.0.0.2'])->save();
        $this->assertSame(1, $w->statuses());
        $this->assertSame(0, $w->statuses());
        $target->forceFill(['last_status' => 'ok', 'last_error' => null])->save();
        $this->assertSame(1, $w->statuses());
        Notification::assertSentToTimes($this->tech, PortflowAlert::class, 2);
        Notification::assertSentTo($this->tech, PortflowAlert::class, fn ($n) => str_contains($n->alert['title'], 'SW-CORE-01 fehlgeschlagen') && $n->alert['lines'] === ['Keine Antwort von 10.0.0.2']);
    }

    public function test_new_drift_after_sync_is_notified_at_progress_level(): void
    {
        Notification::fake();
        $this->prefs($this->tech, ['level' => 'progress']);
        NetworkObserved::dispatch($this->customer->id, 'snmp'); // Grundstand
        $this->port($this->switch, 'Port 1')->update(['expected_speed' => 1000, 'speed' => 100, 'observed_at' => now()]);
        NetworkObserved::dispatch($this->customer->id, 'snmp');
        Notification::assertSentTo($this->tech, PortflowAlert::class, fn ($n) => $n->alert['type'] === 'drift_new' && str_contains($n->alert['lines'][0], 'Port 1'));
        NetworkObserved::dispatch($this->customer->id, 'snmp');
        Notification::assertSentToTimes($this->tech, PortflowAlert::class, 1);
    }

    public function test_failed_login_notifies_only_the_account_owner(): void
    {
        Notification::fake();
        $owner = $this->technician(['username' => 'owner', 'password' => bcrypt('richtig-123')]);
        $this->postJson('/login-spa', ['login' => 'owner', 'password' => 'falsch'])->assertUnauthorized();
        Notification::assertSentTo($owner, PortflowAlert::class, fn ($n) => $n->alert['type'] === 'login_failed');
        Notification::assertNotSentTo($this->tech, PortflowAlert::class);
    }

    public function test_daily_summary_lists_customers_and_skips_empty(): void
    {
        Notification::fake();
        $this->prefs($this->tech, ['level' => 'progress']);
        $quiet = $this->technician();
        $this->prefs($quiet, ['level' => 'progress', 'customer_ids' => [Customer::factory()->create()->id]]);
        $this->finding('critical');
        $this->assertSame(1, app(DailySummary::class)->send());
        Notification::assertSentTo($this->tech, PortflowAlert::class, fn ($n) => $n->alert['type'] === 'daily_summary'
            && str_contains($n->alert['lines'][0], 'Kunde A: 1 kritischer Befund, 1 neuer Befund (24 h)'));
        Notification::assertNotSentTo($quiet, PortflowAlert::class);
    }

    public function test_telegram_channel_escapes_and_inbox_works(): void
    {
        config(['notifications.telegram_bot_token' => '123:geheim', 'notifications.mail' => false]);
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
        $this->prefs($this->tech, ['telegram' => true, 'telegram_chat_id' => '4711']);
        app(Notifier::class)->send(new Alert('x', 'minimal', 'Befund <b>', ['a & b'], $this->customer->id, 'Kunde A', '/customers/x'));
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/bot123:geheim/sendMessage') && $r['chat_id'] === '4711'
            && str_contains($r['text'], 'Befund &lt;b&gt;') && str_contains($r['text'], 'a &amp; b'));

        $this->actingAs($this->tech)->getJson('/api/v1/me/notifications')->assertOk()->assertJsonPath('meta.unread', 1)->assertJsonPath('data.0.title', 'Befund <b>');
        $this->actingAs($this->tech)->postJson('/api/v1/me/notifications/read')->assertOk()->assertJsonPath('unread', 0);
    }

    public function test_settings_api(): void
    {
        $other = Customer::factory()->create();
        $reader = $this->reader();
        $reader->customers()->attach($this->customer);
        $this->actingAs($reader)->getJson('/api/v1/me/notification-settings')->assertOk()->assertJsonPath('data.level', 'minimal')->assertJsonCount(1, 'data.customers');
        $this->actingAs($reader)->putJson('/api/v1/me/notification-settings', ['level' => 'all', 'telegram' => true])->assertStatus(422)->assertJsonValidationErrors('telegram_chat_id');
        $this->actingAs($reader)->putJson('/api/v1/me/notification-settings', ['level' => 'all', 'telegram' => true, 'telegram_chat_id' => '-100123', 'customer_ids' => [$this->customer->id, $other->id]])
            ->assertOk()->assertJsonPath('data.customer_ids', [$this->customer->id]);
        $this->actingAs($reader)->postJson('/api/v1/me/notification-settings/test', ['channel' => 'telegram'])->assertStatus(422);
    }
}
