<?php

namespace Modules\Network\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\Rule;
use Modules\Customers\Models\Customer;
use Modules\Network\Models\DevicePort;
use Modules\Network\Models\DevicePortVlan;
use Modules\Network\Models\JournalEntry;
use Modules\Network\Models\LifecycleEvent;
use Modules\Network\Models\Location;
use Modules\Network\Models\Wlan;
use Modules\Network\Services\DriftDetector;
use Modules\Network\Services\LinkException;
use Modules\Network\Services\LinkRecorder;
use Modules\Network\Services\NetworkGraph;
use Modules\Network\Services\Portview;

/** Fachliche Endpunkte: Erfassung (record_link), Portview, Drift */
class WorkflowController extends Controller
{
    /**
     * POST /customers/{customer}/links – entspricht DEV /api/cli/record_link (CLI, Oberfläche, Mobil).
     */
    public function recordLink(Request $request, Customer $customer, LinkRecorder $recorder): JsonResponse
    {
        $this->authorize('editNetwork', $customer);
        $data = $request->validate([
            'room' => ['nullable', 'string', 'max:255'],
            'room_id' => ['nullable', 'uuid'],
            'site_id' => ['nullable', 'uuid'],
            'outlet_caption' => ['nullable', 'string', 'max:100'],
            'recorded_port' => ['nullable', 'string', 'max:100'],
            'outlet_ports' => ['nullable', 'array', 'max:8'],
            'outlet_ports.*' => ['string', 'max:100'],
            'lldp' => ['nullable', 'array'],
            'lldp.chassis_id' => ['nullable', 'string', 'max:100'],
            'lldp.sys_name' => ['nullable', 'string', 'max:255'],
            'lldp.mgmt_address' => ['nullable', 'string', 'max:100'],
            'lldp.port_id' => ['nullable', 'string', 'max:255'],
            'lldp.port_desc' => ['nullable', 'string', 'max:255'],
            'expected_device' => ['nullable', 'array'],
            'expected_device.name' => ['nullable', 'string', 'max:255'],
            'expected_device.type' => ['nullable', Rule::in(array_keys(config('network.device_types')))],
            'expected_device.mac' => ['nullable', 'string', 'max:20'],
            'cable_type' => ['nullable', 'string', 'max:50'],
            'force' => ['nullable', 'boolean'],
            'dry_run' => ['nullable', 'boolean'],
            'source' => ['nullable', Rule::in(['cli', 'ui', 'mobile', 'api'])],
        ]);
        if (empty($data['outlet_caption']) && empty($data['recorded_port'])) {
            return response()->json(['message' => 'Dose fehlt.', 'errors' => ['outlet_caption' => ['Dose fehlt.']]], 422);
        }

        try {
            $result = $recorder->record($customer, $data, $data['source'] ?? 'api');
        } catch (LinkException $e) {
            return response()->json(['message' => $e->getMessage()] + $e->details, $e->status);
        }

        return response()->json(['data' => $result], $result['dry_run'] ? 200 : 201);
    }

    public function portview(Request $request, Customer $customer): JsonResponse
    {
        $this->authorize('view', $customer);
        $data = $request->validate([
            'port_type' => ['nullable', Rule::in([...array_keys(config('network.port_types')), ...array_keys(config('network.port_media')), 'all'])],
            'cable_type' => ['nullable', 'string', 'max:50'],
            'location_id' => ['nullable', 'uuid'],
            'site_id' => ['nullable', 'uuid'],
            'state' => ['nullable', Rule::in(['complete', 'partial', 'unlinked'])],
            'q' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:1000'],
        ]);
        $portview = new Portview(NetworkGraph::forCustomer($customer->id));
        $rows = $portview->rows($data);
        $result = $this->paginate($rows, $data);
        // Auswahl für den Kabeltyp-Filter: alle Typen der Ketten ohne diesen Filter
        $result['cable_types'] = collect(empty($data['cable_type']) ? $rows : $portview->rows(array_diff_key($data, ['cable_type' => 1])))
            ->pluck('cable_types')->flatten()->unique(fn ($t) => mb_strtolower($t))->sort(SORT_NATURAL | SORT_FLAG_CASE)->values();

        // Untagged-VLAN am Switch-Port (Ist vor Soll) für die Färbung (#26)
        $switchPorts = array_values(array_filter(array_map(fn ($r) => $r['switch']['id'] ?? null, $result['data'])));
        $untagged = $switchPorts === [] ? collect() : DevicePortVlan::query()->whereIn('device_port_id', $switchPorts)
            ->where('tagged', false)->orderBy('is_expected')->get()->groupBy('device_port_id');
        foreach ($result['data'] as &$row) {
            if (isset($row['switch']['id'])) {
                $row['switch']['vlan'] = $untagged->get($row['switch']['id'])?->first()?->vlan;
            }
        }
        unset($row);

        return response()->json($result);
    }

    public function drift(Request $request, Customer $customer): JsonResponse
    {
        $this->authorize('view', $customer);
        $data = $request->validate([
            'device_id' => ['nullable', 'uuid'],
            'class' => ['nullable', 'string'],
            'severity' => ['nullable', Rule::in(['info', 'warn'])],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:1000'],
        ]);
        $items = (new DriftDetector(NetworkGraph::forCustomer($customer->id, withObservations: true)))->detect($data['device_id'] ?? null);
        $summary = array_count_values(array_column($items, 'class'));
        $items = array_values(array_filter($items, fn ($i) => (empty($data['class']) || in_array($i['class'], explode(',', $data['class']), true))
            && (empty($data['severity']) || $i['severity'] === $data['severity'])));

        return response()->json($this->paginate($items, $data) + ['summary' => $summary]);
    }

    /** „Soll übernehmen“ für eine Drift (Ist wird Soll) */
    public function acceptDrift(Request $request, DevicePort $port): JsonResponse
    {
        $this->authorize('update', $port);
        $data = $request->validate(['class' => ['required', Rule::in(DriftDetector::ACCEPTABLE)]]);
        DriftDetector::accept($port, $data['class']);
        JournalEntry::record($port, $port->device->customer_id, 'ui', 'drift_accepted', "Ist als Soll übernommen ({$data['class']}) an {$port->device->name} {$port->name}");

        return response()->json(['message' => 'Soll übernommen.']);
    }

    public function journal(Request $request, Customer $customer): JsonResponse
    {
        $this->authorize('view', $customer);
        $data = $request->validate([
            'subject_type' => ['nullable', 'string', 'max:50'],
            'subject_id' => ['nullable', 'string', 'max:36'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        return response()->json(JournalEntry::query()->where('customer_id', $customer->id)
            ->when($data['subject_type'] ?? null, fn ($q, $t) => $q->where('subject_type', $t))
            ->when($data['subject_id'] ?? null, fn ($q, $id) => $q->where('subject_id', $id))
            ->with('user:id,username,name')->latest('created_at')->latest('id')
            ->paginate($data['per_page'] ?? 50)->withQueryString()
            ->through(fn (JournalEntry $e) => [
                'id' => $e->id, 'subject_type' => $e->subject_type, 'subject_id' => $e->subject_id, 'source' => $e->source,
                'action' => $e->action, 'message' => $e->message, 'data' => $e->data,
                'user' => $e->user ? ['id' => $e->user->id, 'name' => $e->user->name ?: $e->user->username] : null,
                'created_at' => $e->created_at?->toIso8601String(),
            ]));
    }

    /** Stammlisten für Formulare (Typen, Status) */
    public function meta(): JsonResponse
    {
        return response()->json(['data' => [
            'device_types' => config('network.device_types'),
            'port_types' => config('network.port_types'),
            'statuses' => config('network.statuses'),
            'location_types' => Location::TYPES,
            'lifecycle_events' => LifecycleEvent::EVENTS,
            'passthrough_types' => config('network.passthrough_types'),
            'infrastructure_types' => config('network.infrastructure_types'),
            'drift_classes' => DriftDetector::CLASSES,
            'default_cable_type' => config('network.default_cable_type'),
            'default_ports' => config('network.default_ports'),
            'wlan_security' => Wlan::SECURITY,
            'wlan_protocols' => Wlan::PROTOCOLS,
        ]]);
    }

    private function paginate(array $rows, array $data): array
    {
        $perPage = $data['per_page'] ?? 100;
        $page = $data['page'] ?? 1;
        $paginator = new LengthAwarePaginator(array_slice($rows, ($page - 1) * $perPage, $perPage), count($rows), $perPage, $page);

        return ['data' => $paginator->items(), 'meta' => [
            'current_page' => $paginator->currentPage(), 'last_page' => $paginator->lastPage(),
            'per_page' => $perPage, 'total' => $paginator->total(),
        ]];
    }
}
