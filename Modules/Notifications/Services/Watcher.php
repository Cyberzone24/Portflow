<?php

namespace Modules\Notifications\Services;

use Illuminate\Support\Carbon;
use Modules\Customers\Models\Customer;
use Modules\Cybertools\Models\SyncState;
use Modules\Network\Services\DriftDetector;
use Modules\Network\Services\NetworkGraph;
use Modules\Notifications\Models\NotificationState;
use Modules\Notifications\Support\Alert;
use Modules\Security\Models\Finding;
use Modules\Sensors\Models\Sensor;
use Modules\Sensors\Models\SensorJob;
use Modules\Snmp\Models\SnmpTarget;
use Modules\Unifi\Models\UnifiConsole;
use Modules\UserManagement\Support\Permissions;

/**
 * Überwachung (alle 5 min und nach jedem Abgleich): erzeugt Benachrichtigungen aus Zustandswechseln.
 * Erster Lauf merkt sich nur den Stand, damit eine neue Installation nicht mit Altlasten flutet.
 */
class Watcher
{
    public function __construct(private Notifier $notifier) {}

    /** @return array<string, int> gesendete Ereignisse je Art */
    public function run(): array
    {
        return [
            'findings' => $this->findings(),
            'jobs' => $this->jobs(),
            'status' => $this->statuses(),
        ];
    }

    /** Neue offene Befunde ab dem eingestellten Schweregrad, je Kunde gebündelt */
    public function findings(): int
    {
        [$from, $to] = $this->window('cursor:findings', Finding::query()->max('first_seen_at'));
        if (! $from) {
            return 0;
        }
        $min = Finding::rank((string) config('notifications.finding_min_severity', 'high'));
        $severities = array_keys(array_filter(Finding::SEVERITIES, fn ($k) => Finding::rank($k) <= $min, ARRAY_FILTER_USE_KEY));
        $sent = 0;
        Finding::query()->where('first_seen_at', '>', $from)->where('first_seen_at', '<=', $to)->where('status', 'open')->whereIn('severity', $severities)
            ->with('customer:id,name')->orderBySeverity()->get()->groupBy('customer_id')
            ->each(function ($findings) use (&$sent) {
                $customer = $findings->first()->customer;
                $counts = $findings->countBy('severity')->map(fn ($n, $s) => $n.' '.mb_strtolower(Finding::SEVERITIES[$s]))->implode(', ');
                $lines = $findings->take(5)->map(fn (Finding $f) => '• '.Finding::SEVERITIES[$f->severity].': '.$f->title.($f->subject_label ? " ({$f->subject_label})" : ''))->all();
                if ($findings->count() > 5) {
                    $lines[] = __('… und :count weitere', ['count' => $findings->count() - 5]);
                }
                $sent += (int) (bool) $this->notifier->send(new Alert('finding_new', 'minimal', ($findings->count() === 1 ? '1 neuer Befund' : "{$findings->count()} neue Befunde")." ({$counts})", $lines,
                    $customer->id, $customer->name, "/customers/{$customer->id}/security", dedupeKey: 'findings:'.md5($findings->pluck('id')->sort()->implode(','))));
            });

        return $sent;
    }

    /** Abgeschlossene Scans und Änderungen (SNMP über den Statuswechsel des Zugangs) */
    public function jobs(): int
    {
        [$from, $to] = $this->window('cursor:jobs', SensorJob::query()->max('finished_at'));
        if (! $from) {
            return 0;
        }
        $sent = 0;
        $jobs = SensorJob::query()->where('finished_at', '>', $from)->where('finished_at', '<=', $to)->whereIn('type', [...array_keys(SensorJob::TYPES), 'automation'])
            ->with('customer:id,name', 'sensor:id,name')->orderBy('finished_at')->limit(200)->get();
        foreach ($jobs as $job) {
            $customer = $job->customer;
            $failed = $job->status !== 'done' || ($job->type === 'automation' && ($job->result['ok'] ?? true) === false);
            if ($job->type === 'automation') {
                $device = $job->params['device'] ?? __('Gerät');
                $title = $failed ? __('Änderung auf :device fehlgeschlagen', ['device' => $device]) : __('Änderung auf :device ausgeführt', ['device' => $device]);
                $lines = array_filter([$job->error, $job->result['aborted'] ?? null, ...array_slice($job->result['warnings'] ?? [], 0, 3)]);
                $url = '/devices/'.($job->params['device_id'] ?? '');
            } else {
                $label = __(SensorJob::TYPES[$job->type] ?? $job->type);
                $title = $failed ? __('Scan fehlgeschlagen: :label', ['label' => $label]) : __('Scan abgeschlossen: :label', ['label' => $label]);
                $lines = $failed ? array_filter([$job->error]) : array_filter([__('Ziele: :targets', ['targets' => implode(', ', array_slice($job->params['targets'] ?? [], 0, 5))]),
                    isset($job->result['hosts']) ? __(':count Hosts', ['count' => $job->result['hosts']]) : null]);
                $url = "/customers/{$job->customer_id}/scans";
            }
            $sent += (int) (bool) $this->notifier->send(new Alert($job->type.($failed ? '_failed' : '_done'), $failed ? 'minimal' : 'all', $title,
                array_map(fn ($l) => mb_substr((string) $l, 0, 300), array_values($lines)), $customer?->id, $customer?->name, $url, dedupeKey: "job:{$job->id}"));
        }

        return $sent;
    }

    /** Wechsel ok ↔ Fehler bei Abgleichen (UniFi, SNMP, Cybertools) und Sensoren (online ↔ offline) */
    public function statuses(): int
    {
        $sent = 0;
        foreach (UnifiConsole::query()->with('customer:id,name')->whereNotNull('last_sync_at')->get() as $c) {
            $sent += $this->transition("unifi:{$c->id}", $c->last_sync_status === 'failed', __('UniFi-Abgleich „:name“', ['name' => $c->name]), $c->last_sync_error,
                $c->customer, '/settings/integrations');
        }
        foreach (SnmpTarget::query()->with('customer:id,name', 'device:id,name')->whereNotNull('last_poll_at')->get() as $t) {
            $sent += $this->transition("snmp:{$t->id}", $t->last_status === 'failed', "SNMP-Abfrage {$t->device?->name}", $t->last_error,
                $t->customer, "/customers/{$t->customer_id}");
        }
        foreach (SyncState::query()->whereNotNull('last_finished_at')->get() as $s) {
            $sent += $this->transition("cybertools:{$s->key}", $s->last_error !== null, "Cybertools-Abgleich ({$s->key})", $s->last_error,
                null, '/settings/integrations', Permissions::INTEGRATIONS_MANAGE);
        }
        foreach (Sensor::query()->whereNull('revoked_at')->whereNotNull('enrolled_at')->with('customer:id,name')->get() as $s) {
            $state = $s->state();
            $sent += $this->transition("sensor:{$s->id}", $state === 'offline', __('Sensor „:name“', ['name' => $s->name]), $state === 'offline'
                ? __('Zuletzt gesehen :time', ['time' => $s->last_seen_at?->timezone(config('portflow.timezone'))->format('d.m.Y H:i') ?? __('nie')]) : null,
                $s->customer, $s->customer_id ? "/customers/{$s->customer_id}/scans" : '/customers', $s->customer_id ? null : Permissions::INTEGRATIONS_MANAGE,
                failedWord: 'offline', okWord: 'wieder online');
        }

        return $sent;
    }

    /**
     * Neue Abweichungen und verwaiste Ports eines Kunden (nach jedem Abgleich).
     * Gemeldet wird nur, was seit dem letzten Lauf hinzugekommen ist; Hinweise (info) nicht.
     */
    public function drift(Customer $customer): int
    {
        $items = collect((new DriftDetector(NetworkGraph::forCustomer($customer->id, withObservations: true)))->detect())
            ->filter(fn ($i) => $i['severity'] !== 'info');
        $key = "drift:{$customer->id}";
        $previous = NotificationState::get($key);
        NotificationState::put($key, ['ids' => $items->pluck('id')->all(), 'counts' => $items->countBy('class')->all()]);
        if ($previous === null) {
            return 0;
        }
        $known = array_flip($previous['ids'] ?? []);
        $new = $items->reject(fn ($i) => isset($known[$i['id']]));
        $sent = 0;
        foreach ($new->partition(fn ($i) => $i['class'] === 'orphaned-port') as $orphaned => $group) {
            if ($group->isEmpty()) {
                continue;
            }
            $isOrphaned = $orphaned === 0;
            $lines = $group->take(8)->map(fn ($i) => "• {$i['device']['name']} / {$i['port']['name']}: {$i['details']}")->all();
            if ($group->count() > 8) {
                $lines[] = __('… und :count weitere', ['count' => $group->count() - 8]);
            }
            $sent += (int) (bool) $this->notifier->send(new Alert($isOrphaned ? 'orphaned_new' : 'drift_new', 'progress',
                $isOrphaned ? ($group->count() === 1 ? __('1 verwaister Port') : "{$group->count()} verwaiste Ports").' (fehlen im Abgleich)'
                    : ($group->count() === 1 ? '1 neue Abweichung' : "{$group->count()} neue Abweichungen").' Soll/Ist',
                $lines, $customer->id, $customer->name, "/customers/{$customer->id}/drift"));
        }

        return $sent;
    }

    private function transition(string $key, bool $failed, string $subject, ?string $error, ?Customer $customer, string $url, ?string $permission = null,
        string $failedWord = 'fehlgeschlagen', string $okWord = 'wieder erfolgreich'): int
    {
        $stateKey = "status:{$key}";
        $previous = NotificationState::get($stateKey);
        $now = $failed ? 'failed' : 'ok';
        if ($previous === $now) {
            return 0;
        }
        NotificationState::put($stateKey, $now);
        if ($previous === null && ! $failed) {
            return 0;
        }

        return (int) (bool) $this->notifier->send(new Alert(
            $failed ? 'status_failed' : 'status_recovered', $failed ? 'minimal' : 'all', $subject.' '.($failed ? $failedWord : $okWord),
            $failed && $error ? [mb_substr($error, 0, 500)] : [], $customer?->id, $customer?->name, $url, permission: $permission,
        ));
    }

    /**
     * Zeitfenster seit dem letzten Lauf: (bisheriger Höchstwert, aktueller Höchstwert der Spalte].
     * Erster Lauf merkt sich nur den Höchstwert und liefert kein Fenster.
     *
     * @return array{0: ?Carbon, 1: ?Carbon}
     */
    private function window(string $key, mixed $max): array
    {
        $previous = NotificationState::get($key);
        $to = $max ? Carbon::parse($max) : null;
        $from = $previous ? Carbon::parse($previous) : null;
        if (! $from) {
            NotificationState::put($key, ($to ?? now())->toIso8601String());

            return [null, null];
        }
        if ($to && $to->gt($from)) {
            NotificationState::put($key, $to->toIso8601String());

            return [$from, $to];
        }

        return [null, null];
    }
}
