<?php

namespace Modules\Network\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\Customers\Models\Customer;
use Modules\Network\Http\Resources\LocationResource;
use Modules\Network\Models\Attachment;
use Modules\Network\Models\Device;
use Modules\Network\Models\Location;
use Modules\Network\Services\CustomFields;
use Modules\Network\Services\NetworkGraph;
use Modules\Network\Services\Scene3D;

class LocationController extends Controller
{
    /** Alle Orte eines Kunden (flach, mit Pfad) – das Frontend baut daraus den Baum */
    public function index(Request $request, Customer $customer): AnonymousResourceCollection
    {
        $this->authorize('view', $customer);
        $data = $request->validate([
            'site_id' => ['nullable', 'uuid'],
            'type' => ['nullable', Rule::in(array_keys(Location::TYPES))],
        ]);

        $graph = new NetworkGraph($customer->id);
        $graph->locations = Location::query()->where('customer_id', $customer->id)->withCount(['devices', 'attachments'])->get()->keyBy('id')->all();
        $locations = collect($graph->locations)
            ->when($data['site_id'] ?? null, fn ($c, $site) => $c->where('site_id', $site))
            ->when($data['type'] ?? null, fn ($c, $type) => $c->where('type', $type))
            ->each(fn (Location $l) => $l->path_label = $graph->locationPath($l->id))
            ->sortBy(fn (Location $l) => mb_strtolower($l->path_label), SORT_NATURAL)
            ->values();

        return LocationResource::collection($locations);
    }

    public function show(Location $location): LocationResource
    {
        $this->authorize('view', $location);
        $location->path_label = $location->path();

        return new LocationResource($location->loadCount(['devices', 'attachments']));
    }

    /** Rack-Belegung für die 2D-Ansicht: Geräte mit HE, Geräte ohne Position, Gewicht und Traglast */
    public function rack(Location $location): JsonResponse
    {
        $this->authorize('view', $location);
        abort_unless($location->type === Location::RACK, 422, __('Nur Racks haben eine Belegung.'));
        $devices = Device::query()->where('location_id', $location->id)
            ->orderByDesc('rack_position')->orderBy('name')
            ->get(['id', 'name', 'type', 'status', 'manufacturer', 'model', 'rack_position', 'rack_units', 'weight_kg', 'stack_group', 'stack_unit']);
        $row = fn (Device $d) => $d->only(['id', 'name', 'type', 'status', 'manufacturer', 'model', 'rack_position', 'rack_units', 'stack_group', 'stack_unit'])
            + ['weight_kg' => $d->weight_kg !== null ? (float) $d->weight_kg : null];
        [$placed, $unplaced] = $devices->partition(fn (Device $d) => $d->rack_position !== null);
        $used = $placed->sum(fn (Device $d) => $d->rack_units ?: 1);

        return response()->json(['data' => [
            'id' => $location->id,
            'name' => $location->name,
            'path' => $location->path(),
            'rack_units' => $location->rack_units,
            'max_load_kg' => $location->max_load_kg !== null ? (float) $location->max_load_kg : null,
            'load_kg' => round((float) $devices->sum('weight_kg'), 2),
            'used_units' => $used,
            'devices' => $placed->values()->map($row),
            'unplaced' => $unplaced->values()->map($row),
            'can_edit' => request()->user()->can('update', $location),
        ]]);
    }

    /** 3D-Ansicht eines Raums (alle Racks darin) oder eines Racks */
    public function scene(Location $location): JsonResponse
    {
        $this->authorize('view', $location);
        abort_unless(in_array($location->type, [Location::ROOM, Location::RACK], true), 422, __('Die 3D-Ansicht gibt es für Räume und Racks.'));

        return response()->json(['data' => (new Scene3D)->build($location) + ['can_edit' => request()->user()->can('update', $location)]]);
    }

    public function store(Request $request, Customer $customer): JsonResponse
    {
        $this->authorize('editNetwork', $customer);
        $data = $this->checked($request->validate($this->rules($customer)), $customer);
        if (array_key_exists('custom', $data)) {
            $data['custom'] = CustomFields::merge(null, $data['custom'], 'location', $customer->id);
        }
        $location = Location::create($data + ['customer_id' => $customer->id]);
        $location->path_label = $location->path();

        return (new LocationResource($location))->response()->setStatusCode(201);
    }

    public function update(Request $request, Location $location): LocationResource
    {
        $this->authorize('update', $location);
        $data = $this->checked($request->validate($this->rules($location->customer, $location)), $location->customer, $location);
        if (array_key_exists('custom', $data)) {
            $data['custom'] = CustomFields::merge($location->custom, $data['custom'], 'location', $location->customer_id);
        }
        $location->update($data);
        $location->path_label = $location->path();

        return new LocationResource($location);
    }

    /** Löschen nur, wenn leer (keine Unterorte, keine Geräte) – sonst 409 */
    public function destroy(Location $location): JsonResponse
    {
        $this->authorize('delete', $location);
        abort_if($location->children()->exists() || $location->devices()->exists(), 409, __('Der Ort enthält noch Unterorte oder Geräte.'));
        Attachment::query()->where('location_id', $location->id)->get()->each->delete();
        $location->delete();

        return response()->json(null, 204);
    }

    private function rules(Customer $customer, ?Location $current = null): array
    {
        $partial = $current !== null;

        return [
            'site_id' => [$partial ? 'sometimes' : 'required', 'uuid', Rule::exists('sites', 'id')->where('customer_id', $customer->id)],
            'parent_id' => ['nullable', 'uuid', Rule::exists('locations', 'id')->where('customer_id', $customer->id)],
            'type' => [$partial ? 'sometimes' : 'required', Rule::in(array_keys(Location::TYPES))],
            'name' => [$partial ? 'sometimes' : 'required', 'string', 'max:255'],
            'status' => ['sometimes', Rule::in(array_keys(config('network.statuses')))],
            'description' => ['nullable', 'string', 'max:5000'],
            'rack_units' => ['nullable', 'integer', 'min:1', 'max:60'],
            'max_load_kg' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'floor_area_m2' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'width_cm' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'depth_cm' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'pos_x_cm' => ['nullable', 'integer', 'min:-100000', 'max:100000'],
            'pos_y_cm' => ['nullable', 'integer', 'min:-100000', 'max:100000'],
            'rotation' => ['nullable', 'integer', 'min:0', 'max:359'],
            ...CustomFields::rules('location', $customer->id, $partial),
        ];
    }

    /** Fachliche Prüfungen nach der Feldvalidierung (Hierarchie, Duplikate) */
    private function checked(array $data, Customer $customer, ?Location $current = null): array
    {
        $partial = $current !== null;
        $type = $data['type'] ?? $current?->type;
        $siteId = $data['site_id'] ?? $current?->site_id;
        $parentId = array_key_exists('parent_id', $data) ? $data['parent_id'] : $current?->parent_id;
        $parent = $parentId ? Location::find($parentId) : null;

        $errors = [];
        if (! in_array($parent?->type, Location::ALLOWED_PARENTS[$type], true)) {
            $errors['parent_id'] = __(':type kann nicht unter :parent liegen.', ['type' => __(Location::TYPES[$type]), 'parent' => $parent ? __(Location::TYPES[$parent->type]) : __('dem Standort')]);
        }
        if ($parent && $parent->site_id !== $siteId) {
            $errors['parent_id'] = __('Der übergeordnete Ort gehört zu einem anderen Standort.');
        }
        if ($current && $parent && in_array($current->id, array_map(fn ($l) => $l->id, $parent->ancestry()), true)) {
            $errors['parent_id'] = __('Ein Ort kann nicht unter sich selbst liegen.');
        }
        $name = $data['name'] ?? $current?->name;
        $duplicate = Location::query()->where('site_id', $siteId)->where('type', $type)
            ->where(fn ($q) => $parentId ? $q->where('parent_id', $parentId) : $q->whereNull('parent_id'))
            ->whereRaw('LOWER(name) = ?', [mb_strtolower((string) $name)])
            ->when($current, fn ($q) => $q->whereKeyNot($current->id))->exists();
        if ($duplicate) {
            $errors['name'] = __('Diesen Namen gibt es an dieser Stelle schon.');
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
        if (array_key_exists('parent_id', $data) || ! $partial) {
            $data['parent_id'] = $parentId;
        }

        return $data;
    }
}
