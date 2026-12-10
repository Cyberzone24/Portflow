<?php

namespace Modules\Sensors\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Support\Labels;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Modules\Customers\Models\Customer;
use Modules\Network\Models\IpRange;
use Modules\Sensors\Models\ScanHost;
use Modules\Sensors\Models\Sensor;
use Modules\Sensors\Models\SensorJob;
use Modules\Sensors\Models\VulnObservation;
use Modules\Sensors\Services\ScanException;
use Modules\Sensors\Services\SensorJobs;

/** Scan-Aufträge und Discovery-Ergebnisse eines Kunden */
class ScanController extends Controller
{
    public function index(Request $request, Customer $customer): JsonResponse
    {
        $this->authorize('view', $customer);
        $page = SensorJob::query()->where('customer_id', $customer->id)->whereIn('type', array_keys(SensorJob::TYPES))->with(['sensor:id,name', 'requester:id,name'])
            ->latest()->paginate(min((int) $request->query('per_page', 20), 100));

        return response()->json([
            'data' => collect($page->items())->map(fn ($j) => $this->json($j)),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
            'allowed' => collect(SensorJob::TYPES)->mapWithKeys(fn ($label, $type) => [$type => $customer->hasFeature(SensorJob::REQUIRED_FEATURE[$type])]),
            'types' => Labels::tr(SensorJob::TYPES),
        ]);
    }

    /** Historie aller Sensor-Läufe (Scans, SNMP …) mit Diagnose */
    public function runs(Request $request, Customer $customer): JsonResponse
    {
        $this->authorize('view', $customer);
        $types = SensorJobs::types();
        $page = SensorJob::query()->where('customer_id', $customer->id)
            ->when($request->query('type'), fn ($q, $t) => $q->where('type', $t))
            ->when($request->query('status'), fn ($q, $s) => $q->where('status', $s))
            ->with(['sensor:id,name', 'requester:id,name'])->latest()->paginate(min((int) $request->query('per_page', 25), 100));

        return response()->json([
            'data' => collect($page->items())->map(fn ($j) => $this->json($j) + [
                'type_label' => $types[$j->type] ?? $j->type,
                'duration_s' => $j->claimed_at && $j->finished_at ? $j->claimed_at->diffInSeconds($j->finished_at) : null,
            ]),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
            'types' => $types, 'statuses' => Labels::tr(SensorJob::STATUSES),
        ]);
    }

    public function store(Request $request, Customer $customer, SensorJobs $jobs): JsonResponse
    {
        $this->authorize('manageSensors', $customer);
        $data = $request->validate([
            'type' => ['required', Rule::in(array_keys(SensorJob::TYPES))],
            'targets' => ['required_without:ip_range_ids', 'array', 'max:64'],
            'targets.*' => ['string', 'max:49'],
            'ip_range_ids' => ['required_without:targets', 'array', 'max:64'],
            'ip_range_ids.*' => ['uuid', Rule::exists('ip_ranges', 'id')->where('customer_id', $customer->id)],
            'exclude' => ['nullable', 'array', 'max:200'],
            'exclude.*' => ['string', 'max:49'],
            'sensor_id' => ['nullable', 'uuid'],
        ]);
        $targets = array_merge($data['targets'] ?? [], IpRange::query()->whereIn('id', $data['ip_range_ids'] ?? [])->pluck('cidr')->all());
        $sensor = isset($data['sensor_id']) ? Sensor::query()->findOrFail($data['sensor_id']) : null;

        try {
            $job = $jobs->create($data['type'], $customer, $request->user(), $targets, $sensor, $data['exclude'] ?? []);
        } catch (ScanException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['data' => $this->json($job->load(['sensor:id,name', 'requester:id,name']))], 201);
    }

    public function show(SensorJob $job): JsonResponse
    {
        $this->authorize('view', $job->customer);

        return response()->json(['data' => $this->json($job->load(['sensor:id,name', 'requester:id,name']))
            + ['hosts' => ScanHost::query()->where('last_job_id', $job->id)->orderByRaw('length(ip)')->orderBy('ip')->get()->map(fn ($h) => $this->hostJson($h))]
            + ['vulnerabilities' => $job->type === 'vulnerability'
                ? VulnObservation::query()->where('job_id', $job->id)->orderByRaw('length(ip)')->orderBy('ip')->orderBy('port')->get()
                    ->map(fn ($o) => $o->only(['id', 'ip', 'port', 'proto', 'kind', 'cpe', 'product', 'version', 'template', 'name', 'severity', 'cves', 'matched_at']))
                : []]]);
    }

    public function cancel(SensorJob $job, SensorJobs $jobs): JsonResponse
    {
        $this->authorize('manageSensors', $job->customer);
        $jobs->cancel($job);

        return response()->json(['data' => $this->json($job->load(['sensor:id,name', 'requester:id,name']))]);
    }

    public function hosts(Request $request, Customer $customer): JsonResponse
    {
        $this->authorize('view', $customer);
        $search = mb_strtolower(trim((string) $request->query('search')));
        $page = ScanHost::query()->where('customer_id', $customer->id)->with('device:id,name')
            ->when($request->boolean('unknown'), fn ($q) => $q->whereNull('device_id'))
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->where('ip', 'like', "%{$search}%")
                ->orWhereRaw('lower(coalesce(hostname, \'\')) like ?', ["%{$search}%"])->orWhereRaw('lower(coalesce(mac_address, \'\')) like ?', ["%{$search}%"])))
            ->orderByRaw('length(ip)')->orderBy('ip')->paginate(min((int) $request->query('per_page', 100), 500));

        return response()->json([
            'data' => collect($page->items())->map(fn ($h) => $this->hostJson($h)),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    private function json(SensorJob $j): array
    {
        return [
            'id' => $j->id, 'type' => $j->type, 'status' => $j->status, 'params' => $j->params, 'result' => $j->result, 'error' => $j->error,
            'sensor' => $j->sensor ? ['id' => $j->sensor->id, 'name' => $j->sensor->name] : null,
            'requested_by' => $j->requester?->name,
            'created_at' => $j->created_at->toIso8601String(), 'claimed_at' => $j->claimed_at?->toIso8601String(), 'finished_at' => $j->finished_at?->toIso8601String(),
        ];
    }

    private function hostJson(ScanHost $h): array
    {
        return $h->only(['id', 'ip', 'mac_address', 'vendor', 'hostname', 'os', 'services']) + [
            'device' => $h->device ? ['id' => $h->device->id, 'name' => $h->device->name] : null,
            'first_seen_at' => $h->first_seen_at->toIso8601String(), 'last_seen_at' => $h->last_seen_at->toIso8601String(),
        ];
    }
}
