<?php

namespace Modules\Notifications\Services;

use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Modules\Automation\Models\AutomationChange;
use Modules\Customers\Models\Customer;
use Modules\Notifications\Models\NotificationPreference;
use Modules\Notifications\Models\NotificationState;
use Modules\Notifications\Notifications\PortflowAlert;
use Modules\Notifications\Support\Alert;
use Modules\Security\Models\Finding;
use Modules\Sensors\Models\SensorJob;
use Spatie\Activitylog\Models\Activity;

/**
 * Tageszusammenfassung (DEV enqueueDailySummaryIfDue) je Benutzer über seine Kunden:
 * offene kritische/hohe Befunde, neue Befunde, Abweichungen, Fehler der letzten 24 h, vorgemerkte Änderungen,
 * dazu Fehlversuche bei der Anmeldung am eigenen Konto.
 */
class DailySummary
{
    /** @return int Anzahl versendeter Zusammenfassungen */
    public function send(?User $only = null): int
    {
        $perCustomer = $this->perCustomer();
        $assigned = DB::table('customer_user')->get()->groupBy('user_id')->map(fn ($rows) => $rows->pluck('customer_id')->all());
        $sent = 0;
        $users = $only ? collect([$only]) : User::query()->active()->get();
        foreach ($users as $user) {
            $prefs = NotificationPreference::for($user);
            if (! $only && (! $prefs->daily_summary || ! $prefs->allows('progress'))) {
                continue;
            }
            $visible = $perCustomer->filter(fn ($row, $id) => ($user->seesAllCustomers() || in_array($id, $assigned->get($user->id, []), true)) && $prefs->coversCustomer($id));
            $lines = $visible->sortBy('name')->map(fn ($row) => "• {$row['name']}: ".implode(', ', $row['items']))->values()->all();
            $logins = Activity::query()->where('log_name', 'auth')->where('event', 'login_failed')->where('created_at', '>=', now()->subDay())
                ->where(fn ($q) => $q->where('properties->login', $user->username)->when($user->email, fn ($q, $e) => $q->orWhere('properties->login', $e)))->count();
            if ($logins) {
                array_unshift($lines, __('Fehlgeschlagene Anmeldungen an deinem Konto (24 h): :logins', ['logins' => $logins]));
            }
            if (! $lines && config('notifications.daily_skip_empty') && ! $only) {
                continue;
            }
            $alert = new Alert('daily_summary', 'progress', __('Tageszusammenfassung :date', ['date' => now()->timezone(config('portflow.timezone'))->format('d.m.Y')]),
                $lines ?: [__('Keine Auffälligkeiten.')], url: '/customers');
            Notification::send($user, PortflowAlert::from($alert));
            $sent++;
        }

        return $sent;
    }

    /** @return Collection<string, array{name: string, items: list<string>}> nur Kunden mit Auffälligkeiten */
    private function perCustomer(): Collection
    {
        $since = now()->subDay();
        $open = Finding::query()->where('status', 'open')->whereIn('severity', ['critical', 'high'])
            ->selectRaw('customer_id, severity, count(*) as n')->groupBy('customer_id', 'severity')->get()->groupBy('customer_id');
        $new = Finding::query()->where('first_seen_at', '>=', $since)->selectRaw('customer_id, count(*) as n')->groupBy('customer_id')->pluck('n', 'customer_id');
        $failedJobs = SensorJob::query()->where('finished_at', '>=', $since)->whereIn('status', ['failed', 'expired'])
            ->selectRaw('customer_id, count(*) as n')->groupBy('customer_id')->pluck('n', 'customer_id');
        $pending = AutomationChange::query()->where('status', 'pending')->selectRaw('customer_id, count(*) as n')->groupBy('customer_id')->pluck('n', 'customer_id');
        $failedChanges = AutomationChange::query()->where('status', 'failed')->where('executed_at', '>=', $since)
            ->selectRaw('customer_id, count(*) as n')->groupBy('customer_id')->pluck('n', 'customer_id');
        $drift = NotificationState::query()->where('key', 'like', 'drift:%')->get()
            ->mapWithKeys(fn ($s) => [substr($s->key, 6) => collect($s->value['counts'] ?? [])]);

        return Customer::query()->whereNull('archived_at')->get(['id', 'name'])->mapWithKeys(function (Customer $c) use ($open, $new, $failedJobs, $pending, $failedChanges, $drift) {
            $sev = ($open->get($c->id) ?? collect())->pluck('n', 'severity');
            $d = $drift->get($c->id) ?? collect();
            $orphaned = (int) $d->get('orphaned-port', 0);
            $items = array_values(array_filter([
                $sev->get('critical') ? self::n($sev['critical'], 'kritischer Befund', 'kritische Befunde') : null,
                $sev->get('high') ? self::n($sev['high'], 'hoher Befund', 'hohe Befunde') : null,
                $new->get($c->id) ? self::n($new[$c->id], 'neuer Befund', 'neue Befunde').' (24 h)' : null,
                ($d->sum() - $orphaned) > 0 ? self::n($d->sum() - $orphaned, 'Abweichung', 'Abweichungen') : null,
                $orphaned ? self::n($orphaned, __('verwaister Port'), 'verwaiste Ports') : null,
                $failedJobs->get($c->id) ? self::n($failedJobs[$c->id], 'fehlgeschlagener Sensor-Auftrag', __('fehlgeschlagene Sensor-Aufträge')) : null,
                $failedChanges->get($c->id) ? self::n($failedChanges[$c->id], __('fehlgeschlagene Änderung'), __('fehlgeschlagene Änderungen')) : null,
                $pending->get($c->id) ? self::n($pending[$c->id], __('vorgemerkte Änderung'), __('vorgemerkte Änderungen')) : null,
            ]));

            return $items ? [$c->id => ['name' => $c->name, 'items' => $items]] : [];
        });
    }

    private static function n(int|string $count, string $one, string $many): string
    {
        return ((int) $count === 1 ? '1 ' : "{$count} ").((int) $count === 1 ? $one : $many);
    }
}
