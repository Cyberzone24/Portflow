<?php

namespace Modules\Automation\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Support\Labels;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Modules\Automation\Models\AutomationBatch;
use Modules\Automation\Models\AutomationChange;
use Modules\Automation\Models\AutomationTarget;
use Modules\Automation\Services\AutomationBatches;
use Modules\Automation\Services\AutomationException;
use Modules\Automation\Services\AutomationTemplates;
use Modules\Customers\Models\Customer;
use Modules\Network\Models\Device;
use Modules\UserManagement\Support\Permissions;

/**
 * Rollouts über mehrere Geräte (#21): Geräte mit SSH-Zugang, Vorschau, Anlegen, Starten/Fortsetzen, Abbrechen.
 * Lesen mit Kundenzugriff, alles andere mit automation.execute.
 */
class AutomationBatchController extends Controller
{
    public function __construct(private AutomationBatches $batches, private AutomationTemplates $templates) {}

    /** Geräte mit SSH-Zugang (bei Stacks alle Mitglieder) samt Ports und Trunk-Hinweis, dazu die Vorlagen */
    public function devices(Request $request, Customer $customer): JsonResponse
    {
        $this->authorize('view', $customer);
        $targets = AutomationTarget::query()->where('customer_id', $customer->id)->with('device')->get();
        $stacks = $targets->pluck('device.stack_group')->filter()->unique();
        $devices = Device::query()->where('customer_id', $customer->id)
            ->where(fn ($q) => $q->whereIn('id', $targets->pluck('device_id'))->when($stacks->isNotEmpty(), fn ($q) => $q->orWhereIn('stack_group', $stacks)))
            ->with(['ports' => fn ($q) => $q->orderBy('sort')->orderBy('name'), 'ports.vlans', 'location:id,name'])
            ->orderBy('name')->get();

        $data = $devices->map(function (Device $d) use ($targets) {
            $target = $targets->firstWhere('device_id', $d->id)
                ?? ($d->stack_group ? $targets->first(fn ($t) => $t->device?->stack_group === $d->stack_group) : null);

            return [
                'id' => $d->id, 'name' => $d->name, 'type' => $d->type, 'mgmt_ip' => $d->mgmt_ip, 'stack_group' => $d->stack_group,
                'location' => $d->location?->name, 'target_device_id' => $target?->device_id,
                'profile' => $target?->profile, 'profile_label' => $target ? config("automation.profiles.{$target->profile}.label", $target->profile) : null,
                'family' => $target ? config("automation.profiles.{$target->profile}.family") : null,
                'ports' => $d->ports->map(fn ($p) => [
                    'id' => $p->id, 'name' => $p->name, 'observed_name' => $p->observed_name, 'description' => $p->description,
                    'admin_status' => $p->admin_status, 'oper_status' => $p->oper_status, 'coupling' => (bool) $p->coupling,
                    // Trunk, wenn im Soll oder Ist getaggte VLANs anliegen bzw. der Port als Kopplung dokumentiert ist
                    'trunk' => (bool) $p->coupling || $p->vlans->contains(fn ($v) => $v->tagged),
                    'vlans' => $p->vlans->sortBy('vlan')->map(fn ($v) => ['vlan' => $v->vlan, 'tagged' => (bool) $v->tagged, 'expected' => (bool) $v->is_expected])->values(),
                ])->values(),
            ];
        })->values();

        return response()->json([
            'data' => $data,
            'templates' => $this->templates->templates(),
            'families' => collect(config('automation.templates'))->map(fn ($t) => array_keys($t['commands'] ?? []))->all(),
            'strategies' => config('automation.strategies'),
            'can' => ['execute' => $request->user()->can(Permissions::AUTOMATION_EXECUTE)],
        ]);
    }

    public function index(Request $request, Customer $customer): JsonResponse
    {
        $this->authorize('view', $customer);
        $page = AutomationBatch::query()->where('customer_id', $customer->id)->with('requester:id,name', 'starter:id,name', 'changes:id,batch_id,device_id,status')
            ->latest()->paginate(min((int) $request->query('per_page', 25), 100));

        return response()->json([
            'data' => collect($page->items())->map(fn ($b) => $this->batchJson($b)),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
            'statuses' => Labels::tr(AutomationBatch::STATUSES),
        ]);
    }

    /** Vorschau: je Gerät die Änderungen, die ganze Sitzung und Fehler */
    public function preview(Request $request, Customer $customer): JsonResponse
    {
        $this->authorize('view', $customer);
        $this->authorize(Permissions::AUTOMATION_EXECUTE);
        $data = $request->validate($this->rules($customer, true));

        return response()->json(['data' => $this->batches->plan($customer, $data['steps'])]);
    }

    /** Rollout anlegen; mit start=true sofort starten */
    public function store(Request $request, Customer $customer): JsonResponse
    {
        $this->authorize('view', $customer);
        $this->authorize(Permissions::AUTOMATION_EXECUTE);
        $data = $request->validate($this->rules($customer));
        $batch = $this->batches->create($customer, $data['name'], $data['steps'], $data['strategy'] ?? null, $data['stop_on_error'] ?? true, $request->user());
        $message = null;
        if ($request->boolean('start')) {
            try {
                $batch = $this->batches->start($batch, $request->user());
            } catch (AutomationException $e) {
                $message = $e->getMessage();
            }
        }

        return response()->json(['data' => $this->batchJson($batch->refresh()->load('requester', 'starter', 'changes')), 'message' => $message], 201);
    }

    public function show(AutomationBatch $batch): JsonResponse
    {
        $this->authorize('view', $batch->customer);
        $batch->load('requester:id,name', 'starter:id,name');
        $changes = $batch->changes()->with('device:id,name', 'port:id,name,device_id', 'job:id,status,error')->orderBy('batch_position')->get();
        $batch->setRelation('changes', $changes);

        return response()->json([
            'data' => $this->batchJson($batch) + [
                'devices' => $changes->groupBy('device_id')->map(fn ($group) => [
                    'device' => $group->first()->device?->only(['id', 'name']),
                    'status' => $this->deviceStatus($group),
                    'job' => $group->last()->job?->only(['id', 'status', 'error']),
                    'changes' => $group->map(fn (AutomationChange $c) => [
                        'id' => $c->id, 'template' => $c->template, 'template_label' => config("automation.templates.{$c->template}.label", $c->template),
                        'port' => $c->port?->only(['id', 'name']), 'status' => $c->status, 'error' => $c->error,
                        'commands' => $c->commands, 'rollback' => $c->rollback, 'result' => $c->result, 'executed_at' => $c->executed_at?->toIso8601String(),
                    ])->values(),
                ])->values(),
            ],
            'statuses' => Labels::tr(AutomationBatch::STATUSES),
            'change_statuses' => Labels::tr(AutomationChange::STATUSES),
        ]);
    }

    public function start(Request $request, AutomationBatch $batch): JsonResponse
    {
        $this->authorize('view', $batch->customer);
        $this->authorize(Permissions::AUTOMATION_EXECUTE);
        try {
            $batch = $this->batches->start($batch, $request->user());
        } catch (AutomationException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $this->batchJson($batch->load('requester', 'starter', 'changes'))], 202);
    }

    public function cancel(AutomationBatch $batch): JsonResponse
    {
        $this->authorize('view', $batch->customer);
        $this->authorize(Permissions::AUTOMATION_EXECUTE);
        try {
            $batch = $this->batches->cancel($batch);
        } catch (AutomationException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $this->batchJson($batch->load('requester', 'starter', 'changes'))]);
    }

    private function rules(Customer $customer, bool $preview = false): array
    {
        return [
            'name' => [$preview ? 'nullable' : 'required', 'string', 'max:150'],
            'strategy' => ['nullable', Rule::in(array_keys(config('automation.strategies')))],
            'stop_on_error' => ['sometimes', 'boolean'],
            'start' => ['sometimes', 'boolean'],
            'steps' => ['required', 'array', 'min:1', 'max:20'],
            'steps.*.template' => ['required', 'string', Rule::in(array_keys(config('automation.templates')))],
            'steps.*.variables' => ['sometimes', 'array'],
            'steps.*.variables.*' => ['nullable', fn ($attribute, $value, $fail) => is_scalar($value) && mb_strlen((string) $value) <= 500 ? null : $fail(__('Ungültiger Wert.'))],
            'steps.*.targets' => ['required', 'array', 'min:1', 'max:200'],
            'steps.*.targets.*.device_id' => ['required', 'uuid', Rule::exists('devices', 'id')->where('customer_id', $customer->id)],
            'steps.*.targets.*.port_ids' => ['sometimes', 'array', 'max:500'],
            'steps.*.targets.*.port_ids.*' => ['uuid'],
        ];
    }

    private function batchJson(AutomationBatch $b): array
    {
        return [
            'id' => $b->id, 'name' => $b->name, 'status' => $b->status, 'status_label' => __(AutomationBatch::STATUSES[$b->status] ?? $b->status),
            'strategy' => $b->strategy, 'stop_on_error' => $b->stop_on_error,
            'steps' => collect($b->steps)->map(fn ($s) => [
                'template' => $s['template'], 'template_label' => config("automation.templates.{$s['template']}.label", $s['template']),
                'variables' => $s['variables'] ?? [], 'devices' => count($s['targets'] ?? []),
                'ports' => collect($s['targets'] ?? [])->sum(fn ($t) => count($t['port_ids'] ?? [])),
            ])->values(),
            'summary' => $this->batches->summary($b),
            'requested_by' => $b->requester?->name, 'started_by' => $b->starter?->name,
            'created_at' => $b->created_at?->toIso8601String(), 'started_at' => $b->started_at?->toIso8601String(), 'finished_at' => $b->finished_at?->toIso8601String(),
        ];
    }

    private function deviceStatus($changes): string
    {
        $statuses = $changes->pluck('status');

        return match (true) {
            $statuses->contains('queued') => 'running',
            $statuses->contains(fn ($s) => in_array($s, AutomationBatch::CHANGE_ERRORS, true)) => 'failed',
            $statuses->contains('pending') => 'pending',
            $statuses->every(fn ($s) => $s === 'cancelled') => 'cancelled',
            default => 'done',
        };
    }
}
