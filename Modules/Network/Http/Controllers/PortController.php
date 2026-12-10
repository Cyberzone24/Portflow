<?php

namespace Modules\Network\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\Network\Http\Resources\ConnectionResource;
use Modules\Network\Http\Resources\DevicePortResource;
use Modules\Network\Models\Device;
use Modules\Network\Models\DevicePort;
use Modules\Network\Services\CableTrace;
use Modules\Network\Services\ConnectionSuggestions;
use Modules\Network\Services\CustomFields;
use Modules\Network\Services\NetworkGraph;
use Modules\Network\Support\PortNames;

class PortController extends Controller
{
    public function show(DevicePort $port): JsonResponse
    {
        $this->authorize('view', $port);
        $port->load(['device', 'vlans', 'neighbors', 'nodes']);
        $connections = $port->connectionsQuery()->with(['portA.device', 'portB.device', 'expectedPortA.device', 'expectedPortB.device'])->get();

        return response()->json(['data' => (new DevicePortResource($port))->resolve() + [
            'device' => ['id' => $port->device->id, 'name' => $port->device->name, 'type' => $port->device->type],
            'connections' => ConnectionResource::collection($connections)->resolve(),
        ]]);
    }

    /** Ports anlegen: name (einzeln) oder port_groups wie beim Gerät */
    public function store(Request $request, Device $device): JsonResponse
    {
        $this->authorize('update', $device);
        $request->validate([
            'name' => ['required_without:port_groups', 'string', 'max:100'],
            'type' => ['nullable', Rule::in(array_keys(config('network.port_types')))],
            'port_groups' => ['nullable', 'array', 'max:20'],
            'port_groups.*.count' => ['required', 'integer', 'min:1', 'max:512'],
        ]);
        $new = $request->filled('port_groups')
            ? PortNames::generate($request->input('port_groups'))
            : [['name' => $request->input('name'), 'type' => $request->input('type', 'rj45')]];
        $existing = $device->ports()->pluck('name')->map(fn ($n) => PortNames::matchKey($n))->all();
        foreach ($new as $p) {
            if (in_array(PortNames::matchKey($p['name']), $existing, true)) {
                throw ValidationException::withMessages(['name' => __('Port „:name“ gibt es am Gerät schon.', ['name' => $p['name']])]);
            }
            $existing[] = PortNames::matchKey($p['name']);
        }
        $sort = (int) $device->ports()->max('sort');
        $ports = DB::transaction(fn () => collect($new)->map(fn ($p) => $device->ports()->create($p + ['sort' => ++$sort])));

        return response()->json(['data' => DevicePortResource::collection($ports->each->load('vlans'))->resolve()], 201);
    }

    /** Doku und Soll ändern; Ist-Felder sind hier nicht schreibbar (nur Abgleich/Scan) */
    public function update(Request $request, DevicePort $port): DevicePortResource
    {
        $this->authorize('update', $port);
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:100'],
            'sort' => ['sometimes', 'integer', 'min:0'],
            'type' => ['sometimes', Rule::in(array_keys(config('network.port_types')))],
            'status' => ['sometimes', Rule::in(array_keys(config('network.statuses')))],
            'coupling' => ['sometimes', 'boolean'],
            'poe' => ['sometimes', 'boolean'],
            'description' => ['nullable', 'string', 'max:5000'],
            'expected_speed' => ['nullable', 'integer', 'min:1', 'max:800000'],
            'expected_ip' => ['nullable', 'ip'],
            'expected_hostname' => ['nullable', 'string', 'max:255'],
            'expected_dhcp' => ['nullable', 'boolean'],
            'expected_vlans' => ['sometimes', 'array', 'max:4094'],
            'expected_vlans.*.vlan' => ['required', 'integer', 'between:1,4094', 'distinct'],
            'expected_vlans.*.tagged' => ['required', 'boolean'],
            ...CustomFields::rules('port', $port->device->customer_id, true),
        ]);
        if (isset($data['name']) && $port->device->ports()->whereKeyNot($port->id)->get()->contains(fn ($p) => PortNames::same($p->name, $data['name']))) {
            throw ValidationException::withMessages(['name' => __('Diesen Portnamen gibt es am Gerät schon.')]);
        }
        if (isset($data['expected_vlans']) && collect($data['expected_vlans'])->where('tagged', false)->count() > 1) {
            throw ValidationException::withMessages(['expected_vlans' => __('Nur ein untagged VLAN je Port.')]);
        }

        if (array_key_exists('custom', $data)) {
            $data['custom'] = CustomFields::merge($port->custom, $data['custom'], 'port', $port->device->customer_id);
        }
        DB::transaction(function () use ($port, $data) {
            $port->update(collect($data)->except('expected_vlans')->all());
            if (array_key_exists('expected_vlans', $data)) {
                $port->vlans()->where('is_expected', true)->delete();
                foreach ($data['expected_vlans'] as $v) {
                    $port->vlans()->create($v + ['is_expected' => true]);
                }
            }
        });

        return new DevicePortResource($port->fresh()->load('vlans'));
    }

    public function destroy(DevicePort $port): JsonResponse
    {
        $this->authorize('delete', $port);
        DB::transaction(function () use ($port) {
            // Verbindungen ohne diesen Port sind sinnlos (Ist und Planung) – nicht als leere Kabel zurücklassen (#16)
            $port->connectionsQuery()->get()->each->delete();
            $port->delete();
        });

        return response()->json(null, 204);
    }

    /** Kabelverfolgung ab Port (Richtung both/forward/backward, Soll nur wenn Ist leer) */
    public function trace(Request $request, DevicePort $port): JsonResponse
    {
        $this->authorize('view', $port);
        $data = $request->validate([
            'direction' => ['nullable', Rule::in(['both', 'forward', 'backward'])],
            'prefer_expected' => ['nullable', 'boolean'],
            'max_hops' => ['nullable', 'integer', 'min:1', 'max:64'],
        ]);
        $graph = NetworkGraph::forCustomer($port->device->customer_id);
        $trace = new CableTrace($graph, $data['prefer_expected'] ?? true, $data['max_hops'] ?? null);

        return response()->json(['data' => $trace->fromPort($port->id, $data['direction'] ?? 'both')]);
    }

    /** Vorschläge für das andere Ende einer neuen Verbindung */
    public function suggestions(DevicePort $port, ConnectionSuggestions $suggestions): JsonResponse
    {
        $this->authorize('view', $port);

        return response()->json(['data' => $suggestions->for($port->load('device'))]);
    }
}
