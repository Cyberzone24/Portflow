<?php

namespace Modules\Automation\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Support\Labels;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Modules\Automation\Models\AutomationChange;
use Modules\Automation\Models\AutomationTarget;
use Modules\Automation\Services\AutomationException;
use Modules\Automation\Services\AutomationJobs;
use Modules\Automation\Services\AutomationTemplates;
use Modules\Customers\Models\Customer;
use Modules\Network\Models\Device;
use Modules\Network\Models\DevicePort;
use Modules\UserManagement\Support\Permissions;

/**
 * SSH-Automation je Gerät: Zugang (nur Integrationsverwaltung), Vorschau, Änderungen vormerken und ausführen (automation.execute).
 * Passwort, Schlüssel und Passphrase werden nie ausgegeben.
 */
class AutomationController extends Controller
{
    public function __construct(private AutomationTemplates $templates, private AutomationJobs $jobs) {}

    public function show(Request $request, Device $device): JsonResponse
    {
        $this->authorize('view', $device->customer);
        $target = AutomationJobs::targetFor($device);
        if ($target) {
            $this->jobs->reconcile($target);
        }
        $changes = $target ? AutomationChange::query()->where('device_id', $target->device_id)
            ->where(fn ($q) => $q->whereIn('status', AutomationChange::OPEN)->orWhere('updated_at', '>=', now()->subDays(30)))
            ->with('port:id,name,device_id', 'requester:id,name', 'executor:id,name', 'batch:id,name')->latest()->limit(100)->get() : collect();

        return response()->json([
            'data' => $target ? $this->targetJson($target->load('device', 'sensor', 'lastJob')) : null,
            'inherited' => $target && $target->device_id !== $device->id,
            'changes' => $changes->map(fn ($c) => $this->changeJson($c))->values(),
            'profiles' => collect($this->templates->profiles())->map(fn ($p) => __($p['label'])),
            'templates' => $this->templates->templates($target?->profile),
            'strategies' => Labels::tr(config('automation.strategies')),
            'statuses' => Labels::tr(AutomationChange::STATUSES),
            'can' => [
                'manage' => $request->user()->can(Permissions::INTEGRATIONS_MANAGE),
                'execute' => $request->user()->can(Permissions::AUTOMATION_EXECUTE),
            ],
        ]);
    }

    /** Zugang anlegen bzw. ändern; leere Geheimnisse behalten die gespeicherten Werte */
    public function saveTarget(Request $request, Device $device): JsonResponse
    {
        $this->authorize('view', $device->customer);
        $this->authorize(Permissions::INTEGRATIONS_MANAGE);
        $current = AutomationTarget::query()->where('device_id', $device->id)->first();
        $method = $request->input('auth_method', $current?->authMethod() ?? 'password');

        $data = $request->validate([
            'profile' => [$current ? 'sometimes' : 'required', Rule::in(array_keys($this->templates->profiles()))],
            'auth_method' => ['sometimes', Rule::in(['password', 'key'])],
            'username' => [$current ? 'sometimes' : 'required', 'string', 'max:100', 'regex:/^[A-Za-z0-9._@\-]+$/'],
            'password' => [Rule::requiredIf($method === 'password' && ! $current?->password), 'nullable', 'string', 'max:255', 'not_regex:/[\r\n\x00]/'],
            'private_key' => [Rule::requiredIf($method === 'key' && ! $current?->private_key), 'nullable', 'string', 'max:20000', 'regex:/^-----BEGIN [A-Z ]*PRIVATE KEY-----/'],
            'passphrase' => ['nullable', 'string', 'max:255'],
            'host' => ['nullable', 'ip'],
            'port' => ['sometimes', 'integer', 'between:1,65535'],
            'sensor_id' => ['nullable', 'uuid', Rule::exists('sensors', 'id')->where(fn ($q) => $q->where('customer_id', $device->customer_id)->orWhereNull('customer_id'))],
            'strategy' => ['nullable', Rule::in(array_keys(config('automation.strategies')))],
            'save' => ['sometimes', 'boolean'],
            'backup' => ['sometimes', 'boolean'],
            'reset_host_key' => ['sometimes', 'boolean'],
        ]);
        if (! $request->filled('host') && ! $current?->host && ! $device->mgmt_ip) {
            return response()->json(['message' => __('Das Gerät hat keine Management-IP: Adresse angeben.'), 'errors' => ['host' => [__('Adresse fehlt.')]]], 422);
        }
        foreach (AutomationTarget::SECRETS as $secret) {
            if (array_key_exists($secret, $data) && ($data[$secret] === null || $data[$secret] === '')) {
                unset($data[$secret]);
            }
        }
        // Wechsel der Anmeldeart: die andere Art verwerfen
        if ($method === 'password') {
            $data['private_key'] = $data['passphrase'] = null;
        } else {
            $data['password'] = null;
            if (! empty($data['private_key']) && ! $request->filled('passphrase')) {
                $data['passphrase'] = null; // neuer Schlüssel ohne Passphrase
            }
        }
        if ($request->boolean('reset_host_key')) {
            $data['host_key'] = null;
        }
        unset($data['auth_method'], $data['reset_host_key']);

        $target = $current ?? new AutomationTarget(['device_id' => $device->id, 'customer_id' => $device->customer_id]);
        if ($current && isset($data['host']) && $data['host'] !== $current->host) {
            $data['host_key'] = null; // anderes Gerät → Host-Key neu lernen
        }
        $target->fill($data)->save();

        return response()->json(['data' => $this->targetJson($target->refresh()->load('device', 'sensor', 'lastJob'))], $current ? 200 : 201);
    }

    public function deleteTarget(Device $device): JsonResponse
    {
        $this->authorize('view', $device->customer);
        $this->authorize(Permissions::INTEGRATIONS_MANAGE);
        AutomationTarget::query()->where('device_id', $device->id)->delete();

        return response()->json(null, 204);
    }

    /** Vorschau: gerenderte Befehle, ganze Sitzung, Rückbau, Hinweise */
    public function preview(Request $request, Device $device): JsonResponse
    {
        $this->authorize('view', $device->customer);
        $this->authorize(Permissions::AUTOMATION_EXECUTE);
        [$target, $template, $variables, $port] = $this->input($request, $device, $request->validate($this->inputRules($request, true)));
        $profile = $target?->profile ?? $request->input('profile');
        if (! $profile) {
            return response()->json(['message' => __('Kein SSH-Zugang und kein Profil angegeben.')], 422);
        }
        try {
            $r = $this->templates->render($profile, $template, $variables, $port);
        } catch (AutomationException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $r + ['template' => $template, 'session' => $this->templates->session($profile, $r['commands'], $target?->save ?? true)]]);
    }

    /** Änderung vormerken; mit execute=true sofort an den Sensor übergeben */
    public function storeChange(Request $request, Device $device): JsonResponse
    {
        $this->authorize('view', $device->customer);
        $this->authorize(Permissions::AUTOMATION_EXECUTE);
        [$target, $template, $variables, $port] = $this->input($request, $device, $request->validate($this->inputRules($request)));
        if (! $target) {
            return response()->json(['message' => __('Für dieses Gerät ist kein SSH-Zugang hinterlegt.')], 422);
        }
        try {
            $r = $this->templates->render($target->profile, $template, $variables, $port);
        } catch (AutomationException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        $change = AutomationChange::create([
            'customer_id' => $target->customer_id, 'device_id' => $target->device_id, 'device_port_id' => $port?->id,
            'template' => $template, 'profile' => $target->profile, 'variables' => $r['variables'], 'commands' => $r['commands'],
            'rollback' => $r['rollback'] ?: null, 'status' => 'pending', 'requested_by' => $request->user()->id,
        ]);
        $job = null;
        if ($request->boolean('execute')) {
            try {
                $job = $this->jobs->queue($target, collect([$change]), $request->user(), $request->input('strategy'));
            } catch (AutomationException $e) {
                return response()->json(['message' => __(':message Die Änderung bleibt vorgemerkt.', ['message' => $e->getMessage()]), 'data' => $this->changeJson($change->refresh())], 422);
            }
        }

        return response()->json(['data' => $this->changeJson($change->refresh()->load('port', 'requester')), 'warnings' => $r['warnings'], 'job_id' => $job?->id], 201);
    }

    /** Vorgemerkte Änderung entfernen */
    public function cancelChange(AutomationChange $change): JsonResponse
    {
        $this->authorize('view', $change->customer);
        $this->authorize(Permissions::AUTOMATION_EXECUTE);
        if ($change->status !== 'pending') {
            return response()->json(['message' => __('Nur vorgemerkte Änderungen können entfernt werden.')], 422);
        }
        $change->update(['status' => 'cancelled']);

        return response()->json(null, 204);
    }

    /** Vorgemerkte Änderungen (alle oder ausgewählte) in einer Sitzung ausführen */
    public function execute(Request $request, Device $device): JsonResponse
    {
        $this->authorize('view', $device->customer);
        $this->authorize(Permissions::AUTOMATION_EXECUTE);
        $data = $request->validate([
            'change_ids' => ['nullable', 'array'], 'change_ids.*' => ['uuid'],
            'strategy' => ['nullable', Rule::in(array_keys(config('automation.strategies')))],
        ]);
        $target = AutomationJobs::targetFor($device);
        if (! $target) {
            return response()->json(['message' => __('Für dieses Gerät ist kein SSH-Zugang hinterlegt.')], 422);
        }
        $changes = AutomationChange::query()->where('device_id', $target->device_id)->where('status', 'pending')
            ->when($data['change_ids'] ?? null, fn ($q, $ids) => $q->whereIn('id', $ids), fn ($q) => $q->whereNull('batch_id')) // Rollout-Änderungen laufen über den Rollout
            ->orderBy('created_at')->get();
        try {
            $job = $this->jobs->queue($target, $changes, $request->user(), $data['strategy'] ?? null);
        } catch (AutomationException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['job_id' => $job->id, 'changes' => $changes->count()], 202);
    }

    /** Alle Änderungen eines Kunden (Übersicht, Filter nach Status) */
    public function customerChanges(Request $request, Customer $customer): JsonResponse
    {
        $this->authorize('view', $customer);
        $page = AutomationChange::query()->where('customer_id', $customer->id)
            ->when($request->query('status') === 'open', fn ($q) => $q->whereIn('status', AutomationChange::OPEN))
            ->when($request->query('status') && $request->query('status') !== 'open', fn ($q) => $q->where('status', $request->query('status')))
            ->with('device:id,name', 'port:id,name,device_id', 'requester:id,name', 'executor:id,name', 'batch:id,name')
            ->latest()->paginate(min((int) $request->query('per_page', 50), 200));

        return response()->json([
            'data' => collect($page->items())->map(fn ($c) => $this->changeJson($c) + ['device' => $c->device?->only(['id', 'name'])]),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    /** @return array{0: ?AutomationTarget, 1: string, 2: array, 3: ?DevicePort} */
    private function inputRules(Request $request, bool $preview = false): array
    {
        return [
            'template' => ['required_without:from_expected', 'nullable', 'string', 'max:50'],
            'from_expected' => ['sometimes', 'boolean'],
            'variables' => ['sometimes', 'array'],
            'variables.*' => ['nullable', fn ($attribute, $value, $fail) => is_scalar($value) && mb_strlen((string) $value) <= 500 ? null : $fail(__('Ungültiger Wert.'))],
            'port_id' => [Rule::requiredIf($request->boolean('from_expected')), 'nullable', 'uuid'],
            'profile' => [$preview ? 'nullable' : 'prohibited', Rule::in(array_keys($this->templates->profiles()))],
        ];
    }

    private function input(Request $request, Device $device, array $data): array
    {
        $target = AutomationJobs::targetFor($device);
        $port = null;
        if (! empty($data['port_id'])) {
            // Port des Geräts selbst oder (bei Stacks) eines Mitglieds desselben Stacks
            $port = DevicePort::query()->whereKey($data['port_id'])->whereHas('device', fn ($q) => $q->where('customer_id', $device->customer_id)
                ->where(fn ($q) => $q->where('id', $device->id)->when($device->stack_group, fn ($q, $g) => $q->orWhere('stack_group', $g))))->first();
            if (! $port) {
                abort(response()->json(['message' => __('Port gehört nicht zu diesem Gerät.'), 'errors' => ['port_id' => [__('Ungültiger Port.')]]], 422));
            }
        }
        $template = $data['template'] ?? '';
        $variables = $request->input('variables', []);
        if ($request->boolean('from_expected')) {
            try {
                [$template, $expected] = $this->templates->fromExpected($port);
            } catch (AutomationException $e) {
                abort(response()->json(['message' => $e->getMessage()], 422));
            }
            $variables = $expected + $variables;
        }

        return [$target, $template, is_array($variables) ? $variables : [], $port];
    }

    private function targetJson(AutomationTarget $t): array
    {
        $job = $t->lastJob;

        return [
            'id' => $t->id, 'device' => $t->device?->only(['id', 'name', 'mgmt_ip', 'stack_group']), 'sensor' => $t->sensor?->only(['id', 'name']),
            'host' => $t->host, 'address' => $t->address(), 'port' => $t->port, 'profile' => $t->profile,
            'profile_label' => config("automation.profiles.{$t->profile}.label", $t->profile),
            'username' => $t->username, 'auth_method' => $t->authMethod(), 'has_password' => (bool) $t->password, 'has_private_key' => (bool) $t->private_key,
            'has_passphrase' => (bool) $t->passphrase, 'host_key' => $t->host_key, 'strategy' => $t->strategy, 'effective_strategy' => $t->strategy(), 'save' => $t->save,
            'backup' => $t->backup, 'backup_at' => $t->backup_at?->toIso8601String(), 'backup_status' => $t->backup_status, 'backup_error' => $t->backup_error,
            'last_run_at' => $t->last_run_at?->toIso8601String(), 'last_status' => $t->last_status, 'last_error' => $t->last_error,
            'job' => $job ? ['id' => $job->id, 'status' => $job->status, 'created_at' => $job->created_at?->toIso8601String(), 'error' => $job->error,
                'result' => collect($job->result ?? [])->except('transcript')->all()] : null,
        ];
    }

    private function changeJson(AutomationChange $c): array
    {
        return [
            'id' => $c->id, 'template' => $c->template, 'template_label' => config("automation.templates.{$c->template}.label", $c->template),
            'status' => $c->status, 'variables' => $c->variables, 'commands' => $c->commands, 'rollback' => $c->rollback, 'result' => $c->result, 'error' => $c->error,
            'port' => $c->port?->only(['id', 'name', 'device_id']), 'requested_by' => $c->requester?->name, 'executed_by' => $c->executor?->name,
            'batch' => $c->batch_id ? ['id' => $c->batch_id, 'name' => $c->batch?->name] : null,
            'sensor_job_id' => $c->sensor_job_id, 'created_at' => $c->created_at?->toIso8601String(), 'executed_at' => $c->executed_at?->toIso8601String(),
        ];
    }
}
