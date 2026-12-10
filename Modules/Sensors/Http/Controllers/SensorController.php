<?php

namespace Modules\Sensors\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Modules\Customers\Models\Customer;
use Modules\Sensors\Models\ScanPolicy;
use Modules\Sensors\Models\Sensor;
use Modules\Sensors\Models\SensorJob;
use Modules\Sensors\Services\ScanScope;
use Modules\UserManagement\Support\Permissions;

/** Sensoren und Scan-Richtlinien eines Kunden (Recht security.manage) */
class SensorController extends Controller
{
    public function index(Customer $customer): JsonResponse
    {
        $this->authorize('view', $customer);
        $sensors = Sensor::query()->where('customer_id', $customer->id)->with('site')->orderBy('name')->get();
        $local = Sensor::query()->whereNull('customer_id')->whereNull('revoked_at')->whereNotNull('enrolled_at')->orderByDesc('last_seen_at')->first();

        return response()->json(['data' => $sensors->map(fn ($s) => $this->json($s)), 'local' => $local ? $this->json($local) : null]);
    }

    /** Sensor anlegen; das Enrollment-Token steht nur in dieser Antwort */
    public function store(Request $request, Customer $customer): JsonResponse
    {
        $this->authorize('manageSensors', $customer);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'site_id' => ['nullable', 'uuid', Rule::exists('sites', 'id')->where('customer_id', $customer->id)],
        ]);
        $sensor = Sensor::create($data + ['customer_id' => $customer->id]);
        $token = $sensor->issueEnrollmentToken();

        return response()->json(['data' => $this->json($sensor->load('site')) + ['enrollment_token' => $token]], 201);
    }

    public function update(Request $request, Sensor $sensor): JsonResponse
    {
        $this->authorizeSensor($sensor);
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'site_id' => ['nullable', 'uuid', Rule::exists('sites', 'id')->where('customer_id', $sensor->customer_id)],
        ]);
        $sensor->update($data);

        return response()->json(['data' => $this->json($sensor->load('site'))]);
    }

    /** Neues Enrollment-Token (z. B. Sensor neu aufgesetzt); das bisherige Sensor-Token bleibt bis zum Enrollment gültig */
    public function enrollment(Sensor $sensor): JsonResponse
    {
        $this->authorizeSensor($sensor);
        $token = $sensor->issueEnrollmentToken();

        return response()->json(['data' => $this->json($sensor->load('site')) + ['enrollment_token' => $token]]);
    }

    /** Sofort sperren: Token ungültig, offene Jobs werden abgebrochen */
    public function revoke(Sensor $sensor): JsonResponse
    {
        $this->authorizeSensor($sensor);
        $sensor->revoke();
        $sensor->hasMany(SensorJob::class)->whereIn('status', ['queued', 'running'])
            ->update(['status' => 'cancelled', 'finished_at' => now(), 'error' => __('Sensor gesperrt.')]);

        return response()->json(['data' => $this->json($sensor->load('site'))]);
    }

    public function destroy(Sensor $sensor): JsonResponse
    {
        $this->authorizeSensor($sensor);
        $sensor->delete();

        return response()->json(null, 204);
    }

    public function policies(Customer $customer): JsonResponse
    {
        $this->authorize('view', $customer);

        return response()->json(['data' => ScanPolicy::query()->where('customer_id', $customer->id)->get()->map(fn ($p) => $this->policyJson($p))]);
    }

    /** Richtlinie für den Kunden (site_id null) bzw. einen Standort setzen */
    public function savePolicy(Request $request, Customer $customer): JsonResponse
    {
        $this->authorize('manageSensors', $customer);
        $data = $request->validate([
            'site_id' => ['nullable', 'uuid', Rule::exists('sites', 'id')->where('customer_id', $customer->id)],
            'exclusions' => ['nullable', 'array', 'max:500'],
            'exclusions.*' => ['string', 'max:49', function ($a, $v, $fail) {
                if (! ScanScope::normalize($v)) {
                    $fail(__('„:v“ ist keine IPv4-Adresse bzw. kein IPv4-Netz.', ['v' => $v]));
                }
            }],
            'window_start' => ['nullable', 'date_format:H:i', 'required_with:window_end'],
            'window_end' => ['nullable', 'date_format:H:i', 'required_with:window_start'],
            'max_rate' => ['nullable', 'integer', 'between:1,10000'],
            'top_ports' => ['nullable', 'integer', 'between:1,1000'],
        ]);
        $data['exclusions'] = array_values(array_map(fn ($e) => ScanScope::normalize($e), $data['exclusions'] ?? [])) ?: null;
        $policy = ScanPolicy::query()->updateOrCreate(['customer_id' => $customer->id, 'site_id' => $data['site_id'] ?? null], $data);

        return response()->json(['data' => $this->policyJson($policy)]);
    }

    private function authorizeSensor(Sensor $sensor): void
    {
        if ($sensor->isLocal()) {
            $this->authorize(Permissions::INTEGRATIONS_MANAGE);
        } else {
            $this->authorize('manageSensors', $sensor->customer);
        }
    }

    private function json(Sensor $s): array
    {
        return [
            'id' => $s->id, 'customer_id' => $s->customer_id, 'name' => $s->name, 'local' => $s->isLocal(),
            'site' => $s->site ? ['id' => $s->site->id, 'name' => $s->site->name] : null,
            'state' => $s->state(), 'version' => $s->version, 'hostname' => $s->hostname, 'platform' => $s->platform,
            'capabilities' => $s->capabilities ?? [], 'token_hint' => $s->token_hint, 'last_ip' => $s->last_ip,
            'last_seen_at' => $s->last_seen_at?->toIso8601String(), 'enrolled_at' => $s->enrolled_at?->toIso8601String(),
            'enrollment_expires_at' => $s->enrollment_expires_at?->toIso8601String(), 'revoked_at' => $s->revoked_at?->toIso8601String(),
        ];
    }

    private function policyJson(ScanPolicy $p): array
    {
        return ['id' => $p->id, 'site_id' => $p->site_id, 'exclusions' => $p->exclusions ?? [],
            'window_start' => $p->window_start ? substr($p->window_start, 0, 5) : null, 'window_end' => $p->window_end ? substr($p->window_end, 0, 5) : null,
            'max_rate' => $p->max_rate, 'top_ports' => $p->top_ports];
    }
}
