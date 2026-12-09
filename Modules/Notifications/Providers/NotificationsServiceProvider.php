<?php

namespace Modules\Notifications\Providers;

use App\Models\User;
use App\Support\ModuleServiceProvider;
use Illuminate\Auth\Events\Failed;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Modules\Customers\Models\Customer;
use Modules\Network\Events\NetworkObserved;
use Modules\Notifications\Console\NotificationsDailyCommand;
use Modules\Notifications\Console\NotificationsWatchCommand;
use Modules\Notifications\Services\Notifier;
use Modules\Notifications\Services\Watcher;
use Modules\Notifications\Support\Alert;

class NotificationsServiceProvider extends ModuleServiceProvider
{
    protected string $name = 'Notifications';

    protected string $configKey = 'notifications';

    protected array $commands = [NotificationsWatchCommand::class, NotificationsDailyCommand::class];

    public function boot(): void
    {
        parent::boot();

        // Nach jedem Abgleich: neue Abweichungen und verwaiste Ports
        Event::listen(NetworkObserved::class, function (NetworkObserved $event) {
            if ($customer = Customer::find($event->customerId)) {
                app(Watcher::class)->drift($customer);
            }
        });

        // Fehlgeschlagene Anmeldung am eigenen Konto (DEV: Stufe „minimal“)
        Event::listen(Failed::class, function (Failed $event) {
            if ($event->user instanceof User) {
                $ip = $event->credentials['ip'] ?? 'unbekannt';
                app(Notifier::class)->send(new Alert('login_failed', 'minimal', 'Fehlgeschlagene Anmeldung an deinem Konto',
                    ["Von {$ip}, ".now()->timezone(config('portflow.timezone'))->format('d.m.Y H:i'), 'Warst du das nicht, Passwort ändern und den Administrator informieren.'],
                    dedupeKey: "login:{$event->user->id}", onlyUserIds: [$event->user->id]));
            }
        });

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            $schedule->call(fn () => Artisan::call('notifications:watch'))->everyFiveMinutes()->name('notifications-watch')->withoutOverlapping(10);
            if ($at = config('notifications.daily_at')) {
                $schedule->call(fn () => Artisan::call('notifications:daily'))->dailyAt($at)->name('notifications-daily')->withoutOverlapping(60);
            }
            $schedule->call(function () {
                DatabaseNotification::query()->whereNotNull('read_at')
                    ->where('created_at', '<', now()->subDays((int) config('notifications.retention_days', 90)))->delete();
            })->daily()->name('notifications-cleanup');
        });
    }
}
