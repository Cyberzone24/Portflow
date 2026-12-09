<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Str;
use Modules\Automation\Models\AutomationChange;
use Modules\Network\Models\JournalEntry;
use Modules\Network\Tests\NetworkFixtures;
use Modules\Security\Models\CheckRun;
use Modules\Sensors\Models\SensorJob;
use Tests\TestCase;

class CleanupTest extends TestCase
{
    use NetworkFixtures, RefreshDatabase;

    public function test_cleanup_deletes_only_old_finished_history(): void
    {
        $this->buildNetwork();
        $old = now()->subDays(400);
        $user = $this->admin();

        // Journal: Frist 730 Tage → 400 Tage alt bleibt, 800 Tage alt geht
        $keep = JournalEntry::record($this->switch, $this->customer->id, 'ui', 'test', 'neu genug');
        $gone = JournalEntry::record($this->switch, $this->customer->id, 'ui', 'test', 'zu alt');
        JournalEntry::query()->whereKey($keep->id)->update(['created_at' => $old]);
        JournalEntry::query()->whereKey($gone->id)->update(['created_at' => now()->subDays(800)]);

        // Sensor-Jobs: nur abgeschlossene
        $job = fn (string $status) => SensorJob::create(['customer_id' => $this->customer->id, 'type' => 'discovery', 'status' => $status, 'params' => [], 'finished_at' => $status === 'queued' ? null : $old]);
        $doneJob = $job('done');
        $queuedJob = $job('queued');
        SensorJob::query()->update(['updated_at' => $old]);

        // Automation: offene bleiben
        $change = fn (string $status) => AutomationChange::create(['customer_id' => $this->customer->id, 'device_id' => $this->switch->id, 'template' => 'set_port_description',
            'profile' => 'cisco_ios', 'variables' => [], 'commands' => [], 'status' => $status]);
        $done = $change('done');
        $pending = $change('pending');
        AutomationChange::query()->update(['updated_at' => $old]);

        // Benachrichtigungen: nur gelesene
        $note = fn (?string $readAt) => DatabaseNotification::query()->create(['id' => (string) Str::uuid(), 'type' => 'test', 'notifiable_type' => $user->getMorphClass(),
            'notifiable_id' => $user->id, 'data' => [], 'read_at' => $readAt, 'created_at' => $old]);
        $read = $note($old->toDateTimeString());
        $unread = $note(null);

        $run = CheckRun::create(['customer_id' => $this->customer->id, 'trigger' => 'schedule', 'started_at' => $old]);

        // Vorschau ändert nichts
        $this->artisan('portflow:cleanup --dry-run')->assertSuccessful();
        $this->assertTrue(JournalEntry::query()->whereKey($gone->id)->exists());

        $this->artisan('portflow:cleanup')->assertSuccessful();
        $this->assertTrue(JournalEntry::query()->whereKey($keep->id)->exists());
        $this->assertFalse(JournalEntry::query()->whereKey($gone->id)->exists());
        $this->assertFalse(SensorJob::query()->whereKey($doneJob->id)->exists());
        $this->assertTrue(SensorJob::query()->whereKey($queuedJob->id)->exists());
        $this->assertFalse(AutomationChange::query()->whereKey($done->id)->exists());
        $this->assertTrue(AutomationChange::query()->whereKey($pending->id)->exists());
        $this->assertFalse(DatabaseNotification::query()->whereKey($read->id)->exists());
        $this->assertTrue(DatabaseNotification::query()->whereKey($unread->id)->exists());
        $this->assertFalse(CheckRun::query()->whereKey($run->id)->exists());

        // 0 = nie löschen
        config(['portflow.retention.journal' => 0]);
        JournalEntry::query()->whereKey($keep->id)->update(['created_at' => now()->subDays(5000)]);
        $this->artisan('portflow:cleanup')->assertSuccessful();
        $this->assertTrue(JournalEntry::query()->whereKey($keep->id)->exists());
    }
}
