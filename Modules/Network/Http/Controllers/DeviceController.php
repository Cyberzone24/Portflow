<?php

namespace Modules\Network\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Support\Mac;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\Customers\Models\Customer;
use Modules\Network\Http\Resources\DevicePortResource;
use Modules\Network\Http\Resources\DeviceResource;
use Modules\Network\Models\Attachment;
use Modules\Network\Models\Connection;
use Modules\Network\Models\Device;
use Modules\Network\Models\DeviceTemplate;
use Modules\Network\Models\Location;
use Modules\Network\Services\CustomFields;
use Modules\Network\Services\NetworkGraph;
use Modules\Network\Support\PortNames;

class DeviceController extends Controller
{
    public function index(Request $request, Customer $customer): AnonymousResourceCollection
    {
        $this->authorize('view', $customer);
        $data = $request->validate([
            'type' => ['nullable', 'string'],
            'location_id' => ['nullable', 'uuid'],
            'site_id' => ['nullable', 'uuid'],
            'status' => ['nullable', 'string'],
            'source' => ['nullable', 'string'],
            'unplaced' => ['nullable', 'boolean'],   // „Eingangskorb“: ohne Ort (z. B. neu aus UniFi)
            'search' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:500'],
        ]);

        $locationIds = null;
        if (! empty($data['location_id'])) {
            $graph = new NetworkGraph($customer->id);
            $graph->locations = Location::query()->where('customer_id', $customer->id)->get()->keyBy('id')->all();
            $locationIds = $graph->locationWithDescendants($data['location_id']);
        }

        $devices = Device::query()->where('customer_id', $customer->id)
            ->when($data['type'] ?? null, fn ($q, $t) => $q->whereIn('type', explode(',', $t)))
            ->when($locationIds, fn ($q) => $q->whereIn('location_id', $locationIds))
            ->when($data['site_id'] ?? null, fn ($q, $s) => $q->where('site_id', $s))
            ->when($data['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($data['source'] ?? null, fn ($q, $s) => $q->where('source', $s))
            ->when($data['unplaced'] ?? false, fn ($q) => $q->whereNull('location_id'))
            ->search($data['search'] ?? null)
            ->with('location')->withCount('ports')
            ->orderBy('name')
            ->paginate($data['per_page'] ?? 100)->withQueryString();

        return DeviceResource::collection($devices);
    }

    /** Gerät mit Ports, je Port Verbindungen (Gegenstelle, Ist/Soll), LLDP-Nachbarn und Clients */
    public function show(Request $request, Device $device): JsonResponse
    {
        $this->authorize('view', $device);
        $device->load(['location', 'ports.vlans', 'ports.neighbors', 'ports.nodes', 'lifecycleEvents'])->loadCount(['ports', 'attachments']);
        $links = $this->portLinks($device->ports->pluck('id')->all());

        $data = (new DeviceResource($device))->resolve($request);
        $data['ports'] = array_map(fn (array $port) => $port + ['links' => array_values($links[$port['id']] ?? [])],
            DevicePortResource::collection($device->ports)->resolve($request));

        return response()->json(['data' => $data]);
    }

    /** @return array<string, array<string, array>> Port-ID → Verbindungen mit Gegenstelle */
    private function portLinks(array $portIds): array
    {
        if ($portIds === []) {
            return [];
        }
        $connections = Connection::query()
            ->where(fn ($q) => $q->whereIn('port_a_id', $portIds)->orWhereIn('port_b_id', $portIds)
                ->orWhereIn('expected_port_a_id', $portIds)->orWhereIn('expected_port_b_id', $portIds))
            ->with(['portA.device', 'portB.device', 'expectedPortA.device', 'expectedPortB.device'])->get();
        $own = array_flip($portIds);
        $links = [];
        foreach ($connections as $c) {
            foreach ([['port_a_id', 'portB', 'actual'], ['port_b_id', 'portA', 'actual'], ['expected_port_a_id', 'expectedPortB', 'expected'], ['expected_port_b_id', 'expectedPortA', 'expected']] as [$column, $peerRelation, $kind]) {
                $portId = $c->{$column};
                if (! $portId || ! isset($own[$portId])) {
                    continue;
                }
                $peer = $c->{$peerRelation};
                $key = $c->id.'|'.($peer?->id ?? '-');
                $links[$portId][$key] ??= [
                    'connection_id' => $c->id, 'actual' => false, 'expected' => false, 'cable_type' => $c->cable_type, 'cable_name' => $c->cable_name,
                    'length_m' => $c->length_m, 'custom' => (object) ($c->custom ?? []),
                    'peer' => $peer ? ['port_id' => $peer->id, 'port_name' => $peer->name, 'device_id' => $peer->device->id, 'device_name' => $peer->device->name, 'device_type' => $peer->device->type] : null,
                ];
                $links[$portId][$key][$kind] = true;
            }
        }

        return $links;
    }

    /**
     * Gerät anlegen, optional mit Ports in einem Schritt (Patchpanel mit 24 Ports, Switch aus Schema):
     * ports: ["1", "2"] oder port_groups: [{count: 24, prefix: "GE0/0/", start: 1, type: "rj45"}]
     */
    public function store(Request $request, Customer $customer): JsonResponse
    {
        $this->authorize('editNetwork', $customer);
        $data = $this->checked($request->validate($this->rules($customer)), null);
        if (array_key_exists('custom', $data)) {
            $data['custom'] = CustomFields::merge(null, $data['custom'], 'device', $customer->id);
        }
        $request->validate([
            'template_id' => ['nullable', 'uuid', Rule::exists('device_templates', 'id')],
            'default_ports' => ['sometimes', 'boolean'],
            'ports' => ['nullable', 'array', 'max:1024'],
            'ports.*' => ['string', 'max:100'],
            'port_groups' => ['nullable', 'array', 'max:20'],
            'port_groups.*.count' => ['required', 'integer', 'min:1', 'max:512'],
            'port_groups.*.start' => ['nullable', 'integer', 'min:0'],
            'port_groups.*.prefix' => ['nullable', 'string', 'max:50'],
            'port_groups.*.suffix' => ['nullable', 'string', 'max:20'],
            'port_groups.*.pad' => ['nullable', 'integer', 'min:0', 'max:4'],
            'port_groups.*.type' => ['nullable', Rule::in(array_keys(config('network.port_types')))],
        ]);
        // Ports: ausdrücklich angegeben, sonst aus der Vorlage, sonst (auf Wunsch) Standard des Typs
        $template = $request->filled('template_id') ? DeviceTemplate::find($request->input('template_id')) : null;
        $ports = match (true) {
            $request->filled('port_groups') => PortNames::generate($request->input('port_groups')),
            $request->filled('ports') => array_map(fn ($name) => ['name' => $name, 'type' => 'rj45'], $request->input('ports')),
            $template !== null => $template->portRows(),
            $request->boolean('default_ports') => PortNames::generate(config("network.default_ports.{$data['type']}", [])),
            default => [],
        };
        if ($template?->rack_units && empty($data['rack_units'])) {
            // HE-Belegung mit der Höhe aus der Vorlage prüfen
            $data['rack_units'] = $template->rack_units;
            $this->checkRackPlacement($data, null);
        }
        $names = array_map(fn ($p) => PortNames::matchKey($p['name']), $ports);
        if (count($names) !== count(array_unique($names))) {
            throw ValidationException::withMessages(['ports' => __('Portnamen sind nicht eindeutig.')]);
        }

        $device = DB::transaction(function () use ($customer, $data, $ports, $template) {
            // Stammdaten aus der Vorlage, soweit nicht angegeben
            $defaults = $template ? array_filter($template->only(['manufacturer', 'model', 'rack_units', 'weight_kg']), fn ($v) => $v !== null) : [];
            $device = Device::create(array_merge($defaults, array_filter($data, fn ($v) => $v !== null)) + ['customer_id' => $customer->id, 'source' => 'manual']);
            foreach ($ports as $i => $port) {
                $device->ports()->create($port + ['sort' => $i + 1]);
            }

            return $device;
        });

        return (new DeviceResource($device->load(['location', 'ports.vlans'])->loadCount('ports')))->response()->setStatusCode(201);
    }

    public function update(Request $request, Device $device): JsonResponse
    {
        $this->authorize('update', $device);
        $data = $this->checked($request->validate($this->rules($device->customer, $device)), $device);
        if (array_key_exists('custom', $data)) {
            $data['custom'] = CustomFields::merge($device->custom, $data['custom'], 'device', $device->customer_id);
        }
        $device->update($data);

        return (new DeviceResource($device->load('location')))->additional(['warnings' => $this->rackWarnings($device)])->response();
    }

    public function destroy(Device $device): JsonResponse
    {
        $this->authorize('delete', $device);
        DB::transaction(function () use ($device) {
            // Verbindungen an Ports dieses Geräts entfernen (DEV #16: keine leeren Verbindungen zurücklassen)
            $portIds = $device->ports()->pluck('id');
            Connection::query()
                ->where(fn ($q) => $q->whereIn('port_a_id', $portIds)->orWhereIn('port_b_id', $portIds)
                    ->orWhereIn('expected_port_a_id', $portIds)->orWhereIn('expected_port_b_id', $portIds))
                ->get()->each->delete();
            Attachment::query()->where('device_id', $device->id)->get()->each->delete();
            $device->delete();
        });

        return response()->json(null, 204);
    }

    private function rules(Customer $customer, ?Device $current = null): array
    {
        $partial = $current !== null;
        $inCustomer = fn (string $table) => Rule::exists($table, 'id')->where('customer_id', $customer->id);

        return [
            'name' => [$partial ? 'sometimes' : 'required', 'string', 'max:255'],
            'type' => [$partial ? 'sometimes' : 'required', Rule::in(array_keys(config('network.device_types')))],
            'status' => ['sometimes', Rule::in(array_keys(config('network.statuses')))],
            'site_id' => ['nullable', 'uuid', $inCustomer('sites')],
            'location_id' => ['nullable', 'uuid', $inCustomer('locations')],
            'expected_location_id' => ['nullable', 'uuid', $inCustomer('locations')],
            'manufacturer' => ['nullable', 'string', 'max:255'],
            'model' => ['nullable', 'string', 'max:255'],
            'serial' => ['nullable', 'string', 'max:255'],
            'asset_tag' => ['nullable', 'string', 'max:255'],
            'mac_address' => ['nullable', 'string', 'max:20', fn ($a, $v, $fail) => $v && ! Mac::normalize($v) ? $fail(__('Ungültige MAC-Adresse.')) : null],
            'mgmt_ip' => ['nullable', 'ip'],
            'firmware' => ['nullable', 'string', 'max:255'],
            'rack_position' => ['nullable', 'integer', 'min:1', 'max:60'],
            'rack_units' => ['nullable', 'integer', 'min:1', 'max:60'],
            'weight_kg' => ['nullable', 'numeric', 'min:0', 'max:10000'],
            'power_w' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'phase' => ['nullable', Rule::in(Device::PHASES)],
            'stack_group' => ['nullable', 'string', 'max:100'],
            'stack_unit' => ['nullable', 'integer', 'min:1', 'max:16'],
            'description' => ['nullable', 'string', 'max:5000'],
            'cybertools_device_id' => ['nullable', 'integer'],
            ...CustomFields::rules('device', $customer->id, $partial),
        ];
    }

    /** Normalisieren, Standort ableiten, HE-Belegung prüfen */
    private function checked(array $data, ?Device $current): array
    {
        if (array_key_exists('mac_address', $data)) {
            $data['mac_address'] = Mac::normalize($data['mac_address']);
        }
        // Standort aus dem Ort ableiten
        if (! empty($data['location_id'])) {
            $data['site_id'] = Location::find($data['location_id'])->site_id;
        }
        $this->checkRackPlacement($data, $current);

        return $data;
    }

    /** #57: HE-Belegung serverseitig prüfen (Bereich und Überschneidung im selben Rack) */
    private function checkRackPlacement(array $data, ?Device $current): void
    {
        $locationId = array_key_exists('location_id', $data) ? $data['location_id'] : $current?->location_id;
        $position = array_key_exists('rack_position', $data) ? $data['rack_position'] : $current?->rack_position;
        $units = (array_key_exists('rack_units', $data) ? $data['rack_units'] : $current?->rack_units) ?: 1;
        $rack = $locationId ? Location::find($locationId) : null;
        if (! $position || ! $rack || $rack->type !== Location::RACK) {
            return;
        }
        if ($rack->rack_units && $position + $units - 1 > $rack->rack_units) {
            throw ValidationException::withMessages(['rack_position' => __('Das Rack hat nur :rack_units HE.', ['rack_units' => $rack->rack_units])]);
        }
        $clash = Device::query()->where('location_id', $rack->id)->whereNotNull('rack_position')
            ->when($current, fn ($q) => $q->whereKeyNot($current->id))->get()
            ->first(fn (Device $d) => $position <= $d->rack_position + ($d->rack_units ?: 1) - 1 && $d->rack_position <= $position + $units - 1);
        if ($clash) {
            throw ValidationException::withMessages(['rack_position' => __('HE belegt durch „:name“ (HE :rack_position).', ['name' => $clash->name, 'rack_position' => $clash->rack_position])]);
        }
    }

    /** #25: Traglast des Racks (Hinweis, kein Fehler) */
    private function rackWarnings(Device $device): array
    {
        $rack = $device->location;
        if (! $rack || $rack->type !== Location::RACK || ! $rack->max_load_kg) {
            return [];
        }
        $load = (float) Device::query()->where('location_id', $rack->id)->sum('weight_kg');

        return $load > $rack->max_load_kg ? [sprintf(__('Traglast des Racks überschritten: %.1f von %.1f kg.'), $load, $rack->max_load_kg)] : [];
    }
}
