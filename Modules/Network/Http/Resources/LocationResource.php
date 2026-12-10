<?php

namespace Modules\Network\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class LocationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'customer_id' => $this->customer_id,
            'site_id' => $this->site_id,
            'parent_id' => $this->parent_id,
            'type' => $this->type,
            'name' => $this->name,
            'path' => $this->when(isset($this->path_label), fn () => $this->path_label),
            'status' => $this->status,
            'description' => $this->description,
            // Eigene Felder (#59): immer ein Objekt, auch wenn leer
            'custom' => (object) ($this->custom ?? []),
            'rack_units' => $this->rack_units,
            'max_load_kg' => $this->max_load_kg,
            'floor_area_m2' => $this->floor_area_m2,
            'width_cm' => $this->width_cm,
            'depth_cm' => $this->depth_cm,
            'pos_x_cm' => $this->pos_x_cm,
            'pos_y_cm' => $this->pos_y_cm,
            'rotation' => $this->rotation,
            'devices_count' => $this->whenCounted('devices'),
            'attachments_count' => $this->whenCounted('attachments'),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
