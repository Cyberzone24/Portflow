<?php

namespace Modules\Network\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\Network\Models\Device;
use Modules\Network\Models\DeviceTemplate;
use Modules\Network\Support\PortNames;
use Modules\UserManagement\Support\Permissions;

/** Gerätevorlagen: Bibliothek für alle Kunden, gepflegt von Benutzern mit „network.write“ */
class DeviceTemplateController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $type = $request->query('type');

        return response()->json(['data' => DeviceTemplate::query()->when($type, fn ($q) => $q->where('type', $type))
            ->orderBy('name')->get()->map->toApi()]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorize(Permissions::NETWORK_WRITE);
        $data = Arr::except($request->validate($this->rules() + $this->portRules()), ['ports', 'port_groups']);
        $ports = $this->portsFrom($request);
        $template = DeviceTemplate::create($data + ['ports' => $ports, 'created_by' => $request->user()->id]);

        return response()->json(['data' => $template->toApi()], 201);
    }

    /** Bestehendes Gerät als Vorlage speichern (Ports mit Typ und PoE) */
    public function fromDevice(Request $request, Device $device): JsonResponse
    {
        $this->authorize('view', $device);
        $this->authorize(Permissions::NETWORK_WRITE);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('device_templates', 'name')],
            'description' => ['nullable', 'string', 'max:5000'],
        ]);
        $template = DeviceTemplate::create($data + $device->only(['type', 'manufacturer', 'model', 'rack_units', 'weight_kg']) + [
            'ports' => $device->ports()->orderBy('sort')->get()->map(fn ($p) => ['name' => $p->name, 'type' => $p->type, 'poe' => (bool) $p->poe])->all(),
            'created_by' => $request->user()->id,
        ]);

        return response()->json(['data' => $template->toApi()], 201);
    }

    public function update(Request $request, DeviceTemplate $template): JsonResponse
    {
        $this->authorize(Permissions::NETWORK_WRITE);
        $data = Arr::except($request->validate($this->rules($template) + $this->portRules()), ['ports', 'port_groups']);
        if ($request->has('ports') || $request->has('port_groups')) {
            $data['ports'] = $this->portsFrom($request);
        }
        $template->update($data);

        return response()->json(['data' => $template->fresh()->toApi()]);
    }

    public function destroy(DeviceTemplate $template): JsonResponse
    {
        $this->authorize(Permissions::NETWORK_WRITE);
        $template->delete();

        return response()->json(null, 204);
    }

    private function rules(?DeviceTemplate $current = null): array
    {
        $req = $current ? 'sometimes' : 'required';

        return [
            'name' => [$req, 'string', 'max:255', Rule::unique('device_templates', 'name')->ignore($current?->id)],
            'type' => [$req, Rule::in(array_keys(config('network.device_types')))],
            'manufacturer' => ['nullable', 'string', 'max:255'],
            'model' => ['nullable', 'string', 'max:255'],
            'rack_units' => ['nullable', 'integer', 'min:1', 'max:60'],
            'weight_kg' => ['nullable', 'numeric', 'min:0', 'max:10000'],
            'description' => ['nullable', 'string', 'max:5000'],
        ];
    }

    /** Ports als Liste [{name, type, poe}] oder als Gruppen wie beim Anlegen eines Geräts */
    private function portRules(): array
    {
        return [
            'ports' => ['nullable', 'array', 'max:1024'],
            'ports.*.name' => ['required', 'string', 'max:100'],
            'ports.*.type' => ['nullable', Rule::in(array_keys(config('network.port_types')))],
            'ports.*.poe' => ['nullable', 'boolean'],
            'port_groups' => ['nullable', 'array', 'max:20'],
            'port_groups.*.count' => ['required', 'integer', 'min:1', 'max:512'],
            'port_groups.*.start' => ['nullable', 'integer', 'min:0'],
            'port_groups.*.prefix' => ['nullable', 'string', 'max:50'],
            'port_groups.*.suffix' => ['nullable', 'string', 'max:20'],
            'port_groups.*.pad' => ['nullable', 'integer', 'min:0', 'max:4'],
            'port_groups.*.type' => ['nullable', Rule::in(array_keys(config('network.port_types')))],
            'port_groups.*.poe' => ['nullable', 'boolean'],
        ];
    }

    /** Ports aus der (bereits validierten) Anfrage erzeugen */
    private function portsFrom(Request $request): array
    {
        $ports = $request->filled('port_groups')
            ? collect($request->input('port_groups'))->flatMap(fn ($g) => array_map(fn ($p) => $p + ['poe' => (bool) ($g['poe'] ?? false)], PortNames::generate([$g])))->all()
            : array_map(fn ($p) => ['name' => $p['name'], 'type' => $p['type'] ?? 'rj45', 'poe' => (bool) ($p['poe'] ?? false)], $request->input('ports', []));
        $keys = array_map(fn ($p) => PortNames::matchKey($p['name']), $ports);
        if (count($keys) !== count(array_unique($keys))) {
            throw ValidationException::withMessages(['ports' => __('Portnamen sind nicht eindeutig.')]);
        }

        return $ports;
    }
}
