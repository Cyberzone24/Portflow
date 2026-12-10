<?php

namespace Modules\Network\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Support\Labels;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Modules\Customers\Models\Customer;
use Modules\Network\Models\DevicePort;
use Modules\Network\Models\JournalEntry;
use Modules\Network\Models\LifecycleEvent;
use Modules\Network\Models\Location;
use Modules\Network\Models\Wlan;
use Modules\Network\Services\DriftDetector;
use Modules\Network\Services\Exchange\Csv;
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
            return response()->json(['message' => __('Dose fehlt.'), 'errors' => ['outlet_caption' => [__('Dose fehlt.')]]], 422);
        }

        try {
            $result = $recorder->record($customer, $data, $data['source'] ?? 'api');
        } catch (LinkException $e) {
            return response()->json(['message' => $e->getMessage()] + $e->details, $e->status);
        }

        return response()->json(['data' => $result], $result['dry_run'] ? 200 : 201);
    }

    public function portview(Request $request, Customer $customer): JsonResponse|Response
    {
        $this->authorize('view', $customer);
        $data = $request->validate([
            'port_type' => ['nullable', Rule::in([...array_keys(config('network.port_types')), ...array_keys(config('network.port_media')), 'all'])],
            'cable_type' => ['nullable', 'string', 'max:50'],
            'location_id' => ['nullable', 'uuid'],
            'site_id' => ['nullable', 'uuid'],
            'state' => ['nullable', Rule::in(['complete', 'partial', 'unlinked'])],
            'q' => ['nullable', 'string', 'max:100'],
            'sort' => ['nullable', Rule::in(Portview::SORTS)],
            'order' => ['nullable', Rule::in(['asc', 'desc'])],
            'format' => ['nullable', Rule::in(['json', 'csv'])],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:1000'],
        ]);
        $portview = new Portview(NetworkGraph::forCustomer($customer->id));
        // Zähler je Zustand ohne den Zustandsfilter, damit die Auswahl die Mengen zeigt (#60)
        $unfiltered = $portview->rows(array_diff_key($data, ['state' => 1]));
        $rows = empty($data['state']) ? $unfiltered : array_values(array_filter($unfiltered, fn ($r) => $r['state'] === $data['state']));

        if (($data['format'] ?? 'json') === 'csv') {
            $lines = array_map(self::portviewCsvRow(...), $rows);

            return response(Csv::write(array_keys(self::portviewCsvRow(['state' => '', 'cable_types' => []])), $lines), 200, [
                'Content-Type' => 'text/csv; charset=UTF-8',
                'Content-Disposition' => 'attachment; filename="portview-'.Str::slug($customer->name).'-'.now()->format('Y-m-d').'.csv"',
            ]);
        }

        $result = $this->paginate($rows, $data);
        $result['summary'] = array_merge(['complete' => 0, 'partial' => 0, 'unlinked' => 0], array_count_values(array_column($unfiltered, 'state')));
        // Auswahl für den Kabeltyp-Filter: alle Typen der Ketten ohne diesen Filter
        $result['cable_types'] = collect(empty($data['cable_type']) ? $unfiltered : $portview->rows(array_diff_key($data, ['cable_type' => 1, 'state' => 1])))
            ->pluck('cable_types')->flatten()->unique(fn ($t) => mb_strtolower($t))->sort(SORT_NATURAL | SORT_FLAG_CASE)->values();

        return response()->json($result);
    }

    /** Eine Zeile des Portview-Exports, Spaltenüberschriften wie in der Oberfläche */
    private static function portviewCsvRow(array $r): array
    {
        return [
            'Raum' => $r['outlet']['device']['location'] ?? null,
            'Dose' => $r['outlet']['name'] ?? null,
            'Patchpanel' => $r['patchpanel']['device']['name'] ?? null,
            'Patchpanel-Port' => $r['patchpanel']['name'] ?? null,
            'Switch' => $r['switch']['device']['name'] ?? null,
            'Switch-Port' => $r['switch']['name'] ?? null,
            'VLAN untagged' => $r['switch']['vlan'] ?? null,
            'VLAN tagged' => implode(',', $r['switch']['tagged'] ?? []),
            'Speed (Mbit/s)' => $r['switch']['speed'] ?? null,
            'Status' => $r['switch']['oper_status'] ?? null,
            'Endgerät' => $r['end_device']['device']['name'] ?? null,
            'MAC' => $r['end_device']['mac_address'] ?? $r['clients'][0]['mac_address'] ?? null,
            'IP' => $r['end_device']['ip'] ?? $r['clients'][0]['ip'] ?? null,
            'Clients' => implode(', ', array_map(fn ($c) => $c['hostname'] ?: $c['mac_address'], $r['clients'] ?? [])),
            'Kette' => ['complete' => __('vollständig'), 'partial' => 'Teilkette', 'unlinked' => __('ohne Verbindung')][$r['state']] ?? $r['state'],
            'Kabeltypen' => implode(', ', $r['cable_types']),
        ];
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
        JournalEntry::record($port, $port->device->customer_id, 'ui', 'drift_accepted', __('Ist als Soll übernommen (:class) an :name :name2', ['class' => $data['class'], 'name' => $port->device->name, 'name2' => $port->name]));

        return response()->json(['message' => __('Soll übernommen.')]);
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
            'device_types' => Labels::tr(config('network.device_types')),
            'port_types' => Labels::tr(config('network.port_types')),
            'statuses' => Labels::tr(config('network.statuses')),
            'location_types' => Labels::tr(Location::TYPES),
            'lifecycle_events' => Labels::tr(LifecycleEvent::EVENTS),
            'passthrough_types' => config('network.passthrough_types'),
            'infrastructure_types' => config('network.infrastructure_types'),
            'drift_classes' => DriftDetector::CLASSES,
            'default_cable_type' => config('network.default_cable_type'),
            'default_ports' => config('network.default_ports'),
            'wlan_security' => Labels::tr(Wlan::SECURITY),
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
