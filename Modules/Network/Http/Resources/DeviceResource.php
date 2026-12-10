<?php

namespace Modules\Network\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class DeviceResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'customer_id' => $this->customer_id,
            'site_id' => $this->site_id,
            'location_id' => $this->location_id,
            'location' => $this->whenLoaded('location', fn () => $this->location ? ['id' => $this->location->id, 'name' => $this->location->name, 'type' => $this->location->type, 'path' => $this->location->path()] : null),
            'expected_location_id' => $this->expected_location_id,
            'name' => $this->name,
            'type' => $this->type,
            'status' => $this->status,
            'manufacturer' => $this->manufacturer,
            'model' => $this->model,
            'serial' => $this->serial,
            'asset_tag' => $this->asset_tag,
            'mac_address' => $this->mac_address,
            'mgmt_ip' => $this->mgmt_ip,
            'firmware' => $this->firmware,
            'rack_position' => $this->rack_position,
            'rack_units' => $this->rack_units,
            'weight_kg' => $this->weight_kg,
            'power_w' => $this->power_w,
            'phase' => $this->phase,
            'stack_group' => $this->stack_group,
            'stack_unit' => $this->stack_unit,
            'description' => $this->description,
            // Eigene Felder (#59): immer ein Objekt, auch wenn leer
            'custom' => (object) ($this->custom ?? []),
            'source' => $this->source,
            'external_id' => $this->external_id,
            'cybertools_device_id' => $this->cybertools_device_id,
            'last_observed_at' => $this->last_observed_at?->toIso8601String(),
            'ports_count' => $this->whenCounted('ports'),
            'attachments_count' => $this->whenCounted('attachments'),
            'ports' => DevicePortResource::collection($this->whenLoaded('ports')),
            'lifecycle' => $this->whenLoaded('lifecycleEvents', fn () => $this->lifecycleEvents->map(fn ($e) => [
                'id' => $e->id, 'event' => $e->event, 'date' => $e->date->toDateString(), 'note' => $e->note,
            ])),
            'can' => ['update' => $request->user()?->can('update', $this->resource) ?? false],
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
