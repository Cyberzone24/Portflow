<?php

namespace Modules\Automation\Services;

use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Automation\Models\AutomationBatch;
use Modules\Automation\Models\AutomationChange;
use Modules\Automation\Models\AutomationTarget;
use Modules\Customers\Models\Customer;
use Modules\Network\Models\Device;
use Modules\Network\Models\DevicePort;

/**
 * Rollout über mehrere Geräte (#21): Schritte (Vorlage + Variablen + Ziele) werden je Gerät gerendert und als Änderungen vorgemerkt.
 * Ausführung Gerät für Gerät, je Gerät eine SSH-Sitzung; der nächste Job startet erst, wenn der vorige fertig ist.
 * Mit stop_on_error hält der Rollout nach dem ersten Gerät mit Fehler an; nicht ausgeführte Änderungen bleiben vorgemerkt.
 */
class AutomationBatches
{
    public function __construct(private AutomationTemplates $templates, private AutomationJobs $jobs) {}

    /**
     * Schritte prüfen und je Gerät (Ausführungseinheit = SSH-Zugang, bei Stacks der Stack-Master) rendern.
     *
     * @param  list<array{template: string, variables?: array, targets: list<array{device_id: string, port_ids?: list<string>}>}>  $steps
     * @return array{devices: list<array>, errors: int, changes: int}
     */
    public function plan(Customer $customer, array $steps): array
    {
        $deviceIds = collect($steps)->flatMap(fn ($s) => collect($s['targets'] ?? [])->pluck('device_id'))->unique()->values();
        $devices = Device::query()->where('customer_id', $customer->id)->whereIn('id', $deviceIds)->get()->keyBy('id');
        $groups = [];

        foreach ($steps as $index => $step) {
            $template = $step['template'];
            $def = config("automation.templates.{$template}");
            $label = $def['label'] ?? $template;
            $deviceScope = ($def['scope'] ?? 'port') === 'device';
            $variables = is_array($step['variables'] ?? null) ? $step['variables'] : [];

            foreach ($step['targets'] ?? [] as $t) {
                $device = $devices->get($t['device_id']);
                if (! $device) {
                    continue; // Validierung im Controller lässt nur Geräte des Kunden zu
                }
                $target = AutomationJobs::targetFor($device);
                $key = $target?->device_id ?? "none:{$device->id}";
                $groups[$key] ??= [
                    'device' => ($target?->device ?? $device)->only(['id', 'name']), 'target_id' => $target?->id, 'profile' => $target?->profile,
                    'profile_label' => $target ? config("automation.profiles.{$target->profile}.label", $target->profile) : null,
                    'save' => $target?->save ?? true, 'error' => $target ? null : __('Für „:name“ ist kein SSH-Zugang hinterlegt.', ['name' => $device->name]), 'items' => [],
                ];
                if (! $target) {
                    continue;
                }
                $item = fn (?DevicePort $port, array $r = [], ?string $error = null) => [
                    'step' => $index, 'template' => $template, 'template_label' => $label,
                    'port' => $port?->only(['id', 'name', 'device_id']), 'device' => $device->only(['id', 'name']),
                    'variables' => $r['variables'] ?? [], 'commands' => $r['commands'] ?? [], 'rollback' => $r['rollback'] ?? [],
                    'warnings' => $r['warnings'] ?? [], 'error' => $error,
                ];

                if ($deviceScope) {
                    // Stack: Geräte-Vorlage nur einmal je Zugang
                    if (collect($groups[$key]['items'])->contains(fn ($i) => $i['step'] === $index)) {
                        continue;
                    }
                    $groups[$key]['items'][] = $this->render($target, $template, $variables, null, $item);

                    continue;
                }

                $portIds = array_values(array_unique($t['port_ids'] ?? []));
                if (! $portIds) {
                    $groups[$key]['items'][] = $item(null, [], __(':name: keine Ports gewählt.', ['name' => $device->name]));

                    continue;
                }
                $ports = DevicePort::query()->whereIn('id', $portIds)->where('device_id', $device->id)->get()->keyBy('id');
                foreach ($portIds as $portId) {
                    $port = $ports->get($portId);
                    $groups[$key]['items'][] = $port
                        ? $this->render($target, $template, $variables, $port, $item)
                        : $item(null, [], __(':name: Port gehört nicht zu diesem Gerät.', ['name' => $device->name]));
                }
            }
        }

        $errors = 0;
        $changes = 0;
        foreach ($groups as &$g) {
            $ok = collect($g['items'])->whereNull('error');
            $errors += ($g['error'] ? 1 : 0) + collect($g['items'])->whereNotNull('error')->count();
            $changes += $ok->count();
            $g['session'] = $g['profile'] && $ok->isNotEmpty()
                ? $this->templates->session($g['profile'], $ok->flatMap(fn ($i) => $i['commands'])->all(), $g['save'])
                : [];
        }
        unset($g);

        return ['devices' => array_values($groups), 'errors' => $errors, 'changes' => $changes];
    }

    /**
     * Rollout anlegen: alle Änderungen vormerken (Reihenfolge = Reihenfolge der Geräte, darin der Schritte).
     *
     * @throws ValidationException wenn der Plan Fehler enthält
     */
    public function create(Customer $customer, string $name, array $steps, ?string $strategy, bool $stopOnError, User $user): AutomationBatch
    {
        $plan = $this->plan($customer, $steps);
        if ($plan['errors'] > 0 || $plan['changes'] === 0) {
            throw ValidationException::withMessages(['steps' => [$plan['changes'] === 0 ? __('Der Rollout enthält keine Änderungen.') : __('Der Rollout enthält :errors Fehler (siehe Vorschau).', ['errors' => $plan['errors']])]]);
        }

        return DB::transaction(function () use ($customer, $name, $steps, $strategy, $stopOnError, $user, $plan) {
            $batch = AutomationBatch::create([
                'customer_id' => $customer->id, 'name' => $name, 'steps' => $steps, 'strategy' => $strategy,
                'stop_on_error' => $stopOnError, 'status' => 'pending', 'requested_by' => $user->id,
            ]);
            $position = 0;
            foreach ($plan['devices'] as $group) {
                foreach ($group['items'] as $item) {
                    AutomationChange::create([
                        'customer_id' => $customer->id, 'batch_id' => $batch->id, 'batch_position' => ++$position,
                        'device_id' => $group['device']['id'], 'device_port_id' => $item['port']['id'] ?? null,
                        'template' => $item['template'], 'profile' => $group['profile'], 'variables' => $item['variables'],
                        'commands' => $item['commands'], 'rollback' => $item['rollback'] ?: null, 'status' => 'pending', 'requested_by' => $user->id,
                    ]);
                }
            }

            return $batch;
        });
    }

    /** Starten bzw. nach einem Halt fortsetzen; nie ausgeführte (übersprungene) Änderungen kommen wieder dran */
    public function start(AutomationBatch $batch, User $user): AutomationBatch
    {
        if (! in_array($batch->status, ['pending', 'stopped', 'partial'], true)) {
            throw new AutomationException(__('Dieser Rollout kann nicht gestartet werden.'));
        }
        $batch->changes()->where('status', 'skipped')->whereNull('executed_at')->update(['status' => 'pending', 'updated_at' => now()]);
        if (! $batch->changes()->where('status', 'pending')->exists()) {
            throw new AutomationException(__('Keine vorgemerkten Änderungen mehr in diesem Rollout.'));
        }
        $batch->update(['status' => 'running', 'started_by' => $user->id, 'started_at' => now(), 'finished_at' => null]);
        $this->advance($batch);

        return $batch->refresh();
    }

    /** Abbrechen: vorgemerkte Änderungen entfernen; eine laufende Sitzung läuft zu Ende */
    public function cancel(AutomationBatch $batch): AutomationBatch
    {
        if (in_array($batch->status, ['done', 'cancelled'], true)) {
            throw new AutomationException(__('Dieser Rollout ist bereits beendet.'));
        }
        $batch->changes()->where('status', 'pending')->update(['status' => 'cancelled', 'updated_at' => now()]);
        $batch->update(['status' => 'cancelled', 'finished_at' => now()]);

        return $batch;
    }

    /** Aufruf aus AutomationJobs::finish, sobald die Sitzung eines Geräts beendet ist */
    public function jobFinished(AutomationBatch $batch, Collection $changes): void
    {
        if ($batch->status === 'running' && $this->deviceFailed($batch, $changes)) {
            return;
        }
        $this->advance($batch);
    }

    /** Nächstes Gerät an den Sensor geben bzw. den Rollout abschließen (auch per Zeitplan, falls ein Job ohne Ergebnis endet) */
    public function advance(AutomationBatch $batch): void
    {
        DB::transaction(function () use ($batch) {
            $batch = AutomationBatch::query()->whereKey($batch->id)->lockForUpdate()->first();
            if (! $batch || $batch->status !== 'running') {
                return;
            }

            // Jobs ohne Ergebnis (verfallen, abgebrochen) auflösen
            $queued = $batch->changes()->where('status', 'queued')->get();
            foreach ($queued->pluck('device_id')->unique() as $deviceId) {
                $target = AutomationTarget::query()->where('device_id', $deviceId)->first();
                if (! $target) {
                    continue;
                }
                $this->jobs->reconcile($target);
                $resolved = $batch->changes()->where('device_id', $deviceId)->whereIn('id', $queued->pluck('id'))->where('status', '!=', 'queued')->get();
                if ($resolved->isNotEmpty() && $this->deviceFailed($batch, $resolved)) {
                    return;
                }
            }
            if ($batch->changes()->where('status', 'queued')->exists()) {
                return; // Gerät wird gerade bearbeitet
            }

            while ($next = $batch->changes()->where('status', 'pending')->orderBy('batch_position')->first()) {
                $changes = $batch->changes()->where('status', 'pending')->where('device_id', $next->device_id)->orderBy('batch_position')->get();
                $target = AutomationTarget::query()->where('device_id', $next->device_id)->first();
                try {
                    if (! $target) {
                        throw new AutomationException(__('Der SSH-Zugang des Geräts wurde entfernt.'));
                    }
                    $this->jobs->queue($target, $changes, $batch->starter, $batch->strategy);

                    return;
                } catch (AutomationException $e) {
                    if ($e->getCode() === AutomationException::LOCKED) {
                        return; // anderes Gerät-Job läuft noch: der Zeitplan versucht es erneut
                    }
                    AutomationChange::query()->whereIn('id', $changes->pluck('id'))
                        ->update(['status' => 'skipped', 'error' => mb_substr(__('Nicht ausgeführt: :message', ['message' => $e->getMessage()]), 0, 2000), 'updated_at' => now()]);
                    if ($batch->stop_on_error) {
                        $batch->update(['status' => 'stopped']);

                        return;
                    }
                }
            }

            $failed = $batch->changes()->whereIn('status', AutomationBatch::CHANGE_ERRORS)->exists();
            $batch->update(['status' => $failed ? 'partial' : 'done', 'finished_at' => now()]);
        });
    }

    /** Laufende Rollouts weiterschalten (Zeitplan, jede Minute) */
    public function tick(): int
    {
        $batches = AutomationBatch::query()->where('status', 'running')->get();
        foreach ($batches as $batch) {
            $this->advance($batch);
        }

        return $batches->count();
    }

    /** Übersicht: Zähler je Status und Geräte */
    public function summary(AutomationBatch $batch): array
    {
        $changes = $batch->relationLoaded('changes') ? $batch->changes : $batch->changes()->get(['id', 'device_id', 'status']);
        $byDevice = $changes->groupBy('device_id');

        return [
            'changes' => $changes->countBy('status')->all(),
            'total' => $changes->count(),
            'devices' => $byDevice->count(),
            'devices_done' => $byDevice->filter(fn ($c) => $c->every(fn ($x) => ! in_array($x->status, AutomationChange::OPEN, true)))->count(),
            'devices_failed' => $byDevice->filter(fn ($c) => $c->contains(fn ($x) => in_array($x->status, AutomationBatch::CHANGE_ERRORS, true)))->count(),
        ];
    }

    /**
     * Fehler eines Geräts auswerten. Ohne stop_on_error werden zurückgestellte Änderungen übersprungen (sonst Endlosschleife).
     *
     * @return bool true = Rollout angehalten
     */
    private function deviceFailed(AutomationBatch $batch, Collection $changes): bool
    {
        $bad = $changes->filter(fn (AutomationChange $c) => $c->status === 'pending' || in_array($c->status, AutomationBatch::CHANGE_ERRORS, true));
        if ($bad->isEmpty()) {
            return false;
        }
        if ($batch->stop_on_error) {
            $batch->update(['status' => 'stopped']);

            return true;
        }
        // Sitzung kam nicht zustande: als übersprungen markieren, damit der Rollout weiterläuft
        AutomationChange::query()->whereIn('id', $bad->where('status', 'pending')->pluck('id'))
            ->update(['status' => 'skipped', 'executed_at' => null, 'updated_at' => now()]);

        return false;
    }

    private function render(AutomationTarget $target, string $template, array $variables, ?DevicePort $port, callable $item): array
    {
        try {
            return $item($port, $this->templates->render($target->profile, $template, $variables, $port));
        } catch (ValidationException $e) {
            return $item($port, [], ($port ? "{$port->name}: " : '').collect($e->errors())->flatten()->implode(' '));
        } catch (AutomationException $e) {
            return $item($port, [], ($port ? "{$port->name}: " : '').$e->getMessage());
        }
    }
}
