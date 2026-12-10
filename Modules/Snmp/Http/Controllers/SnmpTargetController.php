<?php

namespace Modules\Snmp\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Support\Labels;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Modules\Customers\Models\Customer;
use Modules\Network\Models\Device;
use Modules\Sensors\Models\Sensor;
use Modules\Snmp\Models\SnmpTarget;
use Modules\Snmp\Services\SnmpException;
use Modules\Snmp\Services\SnmpJobs;
use Modules\Snmp\Services\SnmpOids;
use Modules\UserManagement\Support\Permissions;

/** SNMP-Zugänge je Gerät; Community und Passwörter werden nie ausgegeben (nur „gesetzt“) */
class SnmpTargetController extends Controller
{
    public function index(Customer $customer): JsonResponse
    {
        $this->authorize('view', $customer);
        $targets = SnmpTarget::query()->where('customer_id', $customer->id)->with(['device:id,name,type,mgmt_ip,stack_group,stack_unit', 'sensor:id,name', 'lastJob'])
            ->get()->sortBy(fn ($t) => mb_strtolower($t->device?->name ?? ''))->values();

        return response()->json([
            'data' => $targets->map(fn ($t) => $this->json($t)),
            'modules' => Labels::tr(SnmpOids::MODULES),
            'auth_protocols' => SnmpTarget::AUTH_PROTOCOLS,
            'priv_protocols' => SnmpTarget::PRIV_PROTOCOLS,
            'interval_minutes' => (int) config('snmp.interval_minutes', 60),
        ]);
    }

    public function store(Request $request, Customer $customer): JsonResponse
    {
        $this->authorize('view', $customer);
        $this->authorize(Permissions::INTEGRATIONS_MANAGE);
        $target = SnmpTarget::create($this->checked($request, $request->validate($this->rules($request, $customer))) + ['customer_id' => $customer->id]);

        return response()->json(['data' => $this->json($target->load('device', 'sensor'))], 201);
    }

    /** Ändern; leere bzw. fehlende Geheimnisse behalten die gespeicherten Werte */
    public function update(Request $request, SnmpTarget $target): JsonResponse
    {
        $this->authorize('view', $target->customer);
        $this->authorize(Permissions::INTEGRATIONS_MANAGE);
        $data = $this->checked($request, $request->validate($this->rules($request, $target->customer, $target)), $target);
        foreach (SnmpTarget::SECRETS as $secret) {
            if (array_key_exists($secret, $data) && ($data[$secret] === null || $data[$secret] === '')) {
                unset($data[$secret]);
            }
        }
        $target->update($data);

        return response()->json(['data' => $this->json($target->refresh()->load('device', 'sensor', 'lastJob'))]);
    }

    public function destroy(SnmpTarget $target): JsonResponse
    {
        $this->authorize('view', $target->customer);
        $this->authorize(Permissions::INTEGRATIONS_MANAGE);
        $target->delete();

        return response()->json(null, 204);
    }

    /** Jetzt abfragen: Job für den Sensor (Ergebnis kommt asynchron) */
    public function poll(Request $request, SnmpTarget $target, SnmpJobs $jobs): JsonResponse
    {
        $this->authorize('editNetwork', $target->customer);
        try {
            $job = $jobs->queue($target, $request->user());
        } catch (SnmpException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $this->json($target->refresh()->load('device', 'sensor', 'lastJob')), 'job_id' => $job->id], 202);
    }

    /** Interfaces der letzten Abfragen ohne passenden Port, getrennt nach Klasse (physisch, Management, virtuell, System) */
    public function unknownInterfaces(Request $request, Customer $customer): JsonResponse
    {
        $this->authorize('view', $customer);
        $class = $request->query('class');
        $rows = [];
        foreach (SnmpTarget::query()->where('customer_id', $customer->id)->whereNotNull('snapshot')->with('device:id,name')->get() as $t) {
            foreach ($t->snapshot['interfaces'] ?? [] as $i) {
                if (! empty($i['port_id']) || ($class && ($i['class'] ?? null) !== $class)) {
                    continue;
                }
                $rows[] = $i + ['target_id' => $t->id, 'device' => $t->device?->only(['id', 'name']), 'polled_at' => $t->snapshot['polled_at'] ?? null];
            }
        }
        $order = ['physical' => 0, 'mgmt' => 1, 'virtual' => 2, 'system' => 3];
        usort($rows, fn ($a, $b) => [$order[$a['class']] ?? 9, $a['device']['name'] ?? '', $a['index']] <=> [$order[$b['class']] ?? 9, $b['device']['name'] ?? '', $b['index']]);

        return response()->json(['data' => $rows, 'counts' => collect($rows)->countBy('class')]);
    }

    private function rules(Request $request, Customer $customer, ?SnmpTarget $current = null): array
    {
        $req = $current ? 'sometimes' : 'required';
        $version = $request->input('version', $current?->version ?? '2c');

        return [
            'device_id' => [$req, 'uuid', Rule::exists('devices', 'id')->where('customer_id', $customer->id),
                Rule::unique('snmp_targets', 'device_id')->ignore($current?->id)],
            'sensor_id' => ['nullable', 'uuid', Rule::exists('sensors', 'id')->where(fn ($q) => $q->where('customer_id', $customer->id)->orWhereNull('customer_id'))],
            'host' => ['nullable', 'ip'],
            'port' => ['sometimes', 'integer', 'between:1,65535'],
            'version' => [$req, Rule::in(['2c', '3'])],
            'community' => [Rule::requiredIf($version === '2c' && ! $current?->community), 'nullable', 'string', 'max:255', 'not_regex:/[\r\n\x00]/'],
            'username' => [Rule::requiredIf($version === '3' && ! $current?->username), 'nullable', 'string', 'max:100', 'not_regex:/[\s\x00]/'],
            'auth_protocol' => ['nullable', Rule::in(SnmpTarget::AUTH_PROTOCOLS)],
            'auth_password' => ['nullable', 'string', 'min:8', 'max:255', 'not_regex:/[\r\n\x00]/'],
            'priv_protocol' => ['nullable', Rule::in(SnmpTarget::PRIV_PROTOCOLS)],
            'priv_password' => ['nullable', 'string', 'min:8', 'max:255', 'not_regex:/[\r\n\x00]/'],
            'modules' => ['nullable', 'array'],
            'modules.*' => [Rule::in(array_keys(SnmpOids::MODULES))],
            'interval_minutes' => ['nullable', 'integer', 'between:5,10080'],
            'enabled' => ['sometimes', 'boolean'],
        ];
    }

    /** Querprüfungen: authPriv braucht Auth, ohne Host braucht das Gerät eine Management-IP */
    private function checked(Request $request, array $data, ?SnmpTarget $current = null): array
    {
        $version = $request->input('version', $current?->version ?? '2c');
        if ($version === '3' && ! empty($data['priv_password']) && empty($data['auth_password']) && ! $current?->auth_password) {
            abort(response()->json(['message' => __('Verschlüsselung (Priv) setzt Authentifizierung voraus.'), 'errors' => ['auth_password' => [__('Für authPriv ist ein Auth-Passwort nötig.')]]], 422));
        }
        if (! $request->filled('host') && ! $current?->host) {
            $deviceId = $data['device_id'] ?? $current?->device_id;
            if (! Device::query()->whereKey($deviceId)->value('mgmt_ip')) {
                abort(response()->json(['message' => __('Das Gerät hat keine Management-IP: Adresse angeben.'), 'errors' => ['host' => [__('Adresse fehlt.')]]], 422));
            }
        }

        return $data;
    }

    private function json(SnmpTarget $t): array
    {
        $job = $t->lastJob;

        return [
            'id' => $t->id, 'device' => $t->device ? $t->device->only(['id', 'name', 'type', 'mgmt_ip', 'stack_group', 'stack_unit']) : null,
            'sensor' => $t->sensor?->only(['id', 'name']), 'host' => $t->host, 'address' => $t->address(), 'port' => $t->port, 'version' => $t->version,
            'has_community' => (bool) $t->community, 'username' => $t->username, 'auth_protocol' => $t->auth_protocol, 'has_auth_password' => (bool) $t->auth_password,
            'priv_protocol' => $t->priv_protocol, 'has_priv_password' => (bool) $t->priv_password, 'security_level' => $t->securityLevel(),
            'modules' => $t->modules, 'interval_minutes' => $t->interval_minutes, 'enabled' => $t->enabled,
            'last_poll_at' => $t->last_poll_at?->toIso8601String(), 'last_status' => $t->last_status, 'last_error' => $t->last_error, 'last_stats' => $t->last_stats,
            'system' => $t->snapshot['system'] ?? null,
            'job' => $job ? ['id' => $job->id, 'status' => $job->status, 'created_at' => $job->created_at?->toIso8601String(), 'error' => $job->error] : null,
        ];
    }
}
