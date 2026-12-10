<?php

namespace Modules\Security\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Modules\Customers\Models\Customer;
use Modules\Network\Models\DevicePort;
use Modules\Network\Models\JournalEntry;
use Modules\Security\Models\CheckRun;
use Modules\Security\Models\Finding;
use Modules\Security\Models\RuleSetting;
use Modules\Security\Services\CheckRunner;
use Modules\Security\Services\RuleRegistry;

/** Befunde und Prüfregeln eines Kunden */
class FindingController extends Controller
{
    public function __construct(private RuleRegistry $registry) {}

    /** Übersicht: offene Befunde je Schweregrad, Regeln mit Status, letzter Prüflauf */
    public function summary(Customer $customer): JsonResponse
    {
        $this->authorize('view', $customer);
        $settings = RuleSetting::query()->where('customer_id', $customer->id)->get()->keyBy('rule');
        $counts = Finding::query()->where('customer_id', $customer->id)->whereIn('status', ['open', 'accepted'])
            ->selectRaw('rule, status, severity, count(*) as n')->groupBy('rule', 'status', 'severity')->get();
        $disabled = $settings->where('enabled', false)->keys()->all();
        $active = $counts->where('status', 'open')->reject(fn ($c) => in_array($c->rule, $disabled, true));
        $last = CheckRun::query()->where('customer_id', $customer->id)->latest('started_at')->first();

        return response()->json(['data' => [
            'open' => collect(Finding::SEVERITIES)->map(fn ($l, $sev) => (int) $active->where('severity', $sev)->sum('n')),
            'accepted' => (int) $counts->where('status', 'accepted')->reject(fn ($c) => in_array($c->rule, $disabled, true))->sum('n'),
            'rules' => $this->registry->catalogue()->map(fn ($r) => $r + [
                'enabled' => $settings->get($r['key'])?->enabled ?? true,
                'options' => (object) ($settings->get($r['key'])?->options ?? []),
                'open' => (int) $counts->where('rule', $r['key'])->where('status', 'open')->sum('n'),
            ]),
            'last_run' => $last ? ['started_at' => $last->started_at->toIso8601String(), 'finished_at' => $last->finished_at?->toIso8601String(),
                'trigger' => $last->trigger, 'stats' => $last->stats, 'error' => $last->error] : null,
            'can_manage' => request()->user()->can('manageSecurity', $customer),
        ]]);
    }

    public function index(Request $request, Customer $customer): JsonResponse
    {
        $this->authorize('view', $customer);
        $data = $request->validate([
            'status' => ['nullable', Rule::in(['open', 'accepted', 'fixed', 'all'])],
            'severity' => ['nullable', 'string'],
            'rule' => ['nullable', 'string', 'max:60'],
            'search' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'between:1,200'],
        ]);
        $disabled = RuleSetting::query()->where('customer_id', $customer->id)->where('enabled', false)->pluck('rule');
        $status = $data['status'] ?? 'open';

        $query = Finding::query()->where('customer_id', $customer->id)
            ->when($status !== 'all', fn ($q) => $q->where('status', $status))
            ->when(! empty($data['severity']), fn ($q) => $q->whereIn('severity', explode(',', $data['severity'])))
            ->when(! empty($data['rule']), fn ($q) => $q->where('rule', $data['rule']))
            ->when(empty($data['rule']) && $disabled->isNotEmpty(), fn ($q) => $q->whereNotIn('rule', $disabled))
            ->when(! empty($data['search']), function ($q) use ($data) {
                $like = '%'.mb_strtolower($data['search']).'%';
                $q->where(fn ($q) => $q->whereRaw('lower(title) like ?', [$like])->orWhereRaw('lower(coalesce(subject_label, \'\')) like ?', [$like])
                    ->orWhereRaw('lower(coalesce(host, \'\')) like ?', [$like]));
            })
            ->with('acceptedBy:id,name')
            ->orderBySeverity()->orderByDesc('last_seen_at');

        $page = $query->paginate($data['per_page'] ?? 50);
        $rules = $this->registry->all();

        return response()->json([
            'data' => collect($page->items())->map(fn (Finding $f) => $this->json($f, $rules)),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    public function run(Request $request, Customer $customer, CheckRunner $runner): JsonResponse
    {
        $this->authorize('manageSecurity', $customer);
        $run = $runner->run($customer, 'manual', $request->user()->id);

        return response()->json(['data' => ['stats' => $run->stats, 'finished_at' => $run->finished_at?->toIso8601String()]]);
    }

    /** Akzeptieren (Risiko bewusst getragen) mit Begründung und optionalem Ablaufdatum */
    public function accept(Request $request, Finding $finding): JsonResponse
    {
        $this->authorize('manageSecurity', $finding->customer);
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:2000'],
            'until' => ['nullable', 'date', 'after:today'],
        ], ['reason.required' => __('Bitte eine Begründung angeben.'), 'until.after' => __('Das Ablaufdatum muss in der Zukunft liegen.')]);
        abort_if($finding->status === 'fixed', 422, __('Behobene Befunde können nicht akzeptiert werden.'));

        $finding->update(['status' => 'accepted', 'accepted_reason' => $data['reason'], 'accepted_until' => $data['until'] ?? null,
            'accepted_by' => $request->user()->id, 'accepted_at' => now()]);
        JournalEntry::record($finding, $finding->customer_id, 'ui', 'finding_accepted',
            ($finding->accepted_until
                ? __('Befund akzeptiert: :title (bis :date) – :reason', ['title' => $finding->title, 'date' => $finding->accepted_until->format('d.m.Y'), 'reason' => $data['reason']])
                : __('Befund akzeptiert: :title – :reason', ['title' => $finding->title, 'reason' => $data['reason']])));

        return response()->json(['data' => $this->json($finding->load('acceptedBy:id,name'), $this->registry->all())]);
    }

    public function reopen(Finding $finding): JsonResponse
    {
        $this->authorize('manageSecurity', $finding->customer);
        abort_unless($finding->status === 'accepted', 422, __('Nur akzeptierte Befunde können wieder geöffnet werden.'));
        $finding->update(['status' => 'open', 'accepted_reason' => null, 'accepted_until' => null, 'accepted_by' => null, 'accepted_at' => null]);
        JournalEntry::record($finding, $finding->customer_id, 'ui', 'finding_reopened', __('Akzeptanz zurückgenommen: :title', ['title' => $finding->title]));

        return response()->json(['data' => $this->json($finding, $this->registry->all())]);
    }

    /** Regel je Kunde ein-/ausschalten bzw. Optionen setzen */
    public function updateRule(Request $request, Customer $customer, string $rule): JsonResponse
    {
        $this->authorize('manageSecurity', $customer);
        $definition = $this->registry->get($rule);
        abort_unless($definition, 404, __('Unbekannte Regel.'));
        $data = $request->validate([
            'enabled' => ['sometimes', 'boolean'],
            'options' => ['sometimes', 'nullable', 'array'],
        ]);
        $options = array_intersect_key($data['options'] ?? [], $definition->defaults());
        foreach ($options as $key => $value) {
            if (gettype($value) !== gettype($definition->defaults()[$key]) && ! (is_int($value) && is_float($definition->defaults()[$key]))) {
                abort(422, __('Option „:key“ hat den falschen Typ.', ['key' => $key]));
            }
        }

        $setting = RuleSetting::query()->firstOrNew(['customer_id' => $customer->id, 'rule' => $rule]);
        $setting->fill(['updated_by' => $request->user()->id]
            + (array_key_exists('enabled', $data) ? ['enabled' => $data['enabled']] : [])
            + (array_key_exists('options', $data) ? ['options' => $options ?: null] : []));
        $setting->enabled ??= true;
        $setting->save();

        return response()->json(['data' => ['rule' => $rule, 'enabled' => $setting->enabled, 'options' => (object) ($setting->options ?? [])]]);
    }

    private function json(Finding $f, array $rules): array
    {
        $link = match ($f->subject_type) {
            'Device' => ['type' => 'device', 'id' => $f->subject_id],
            'DevicePort' => ['type' => 'device', 'id' => $f->data['device_id'] ?? DevicePort::query()->whereKey($f->subject_id)->value('device_id'), 'port' => $f->subject_id],
            'Wlan', 'IpRange', 'Vlan' => ['type' => 'networks'],
            'ScanHost' => ['type' => 'scans'],
            default => null,
        };

        return $f->only(['id', 'rule', 'rule_version', 'source', 'severity', 'title', 'details', 'subject_type', 'subject_id', 'subject_label',
            'host', 'service', 'cve', 'data', 'status', 'accepted_reason', 'site_id'])
            + [
                'rule_name' => isset($rules[$f->rule]) ? $rules[$f->rule]->name() : $f->rule,
                'link' => $link,
                'accepted_until' => $f->accepted_until?->toDateString(),
                'accepted_at' => $f->accepted_at?->toIso8601String(),
                'accepted_by' => $f->acceptedBy?->name,
                'first_seen_at' => $f->first_seen_at->toIso8601String(),
                'last_seen_at' => $f->last_seen_at->toIso8601String(),
                'fixed_at' => $f->fixed_at?->toIso8601String(),
            ];
    }
}
