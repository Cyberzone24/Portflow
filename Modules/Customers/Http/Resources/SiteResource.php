<?php

namespace Modules\Customers\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SiteResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'customer_id' => $this->customer_id,
            'name' => $this->name,
            'street' => $this->street,
            'address_addition' => $this->address_addition,
            'zip_code' => $this->zip_code,
            'city' => $this->city,
            'country' => $this->country,
            'lat' => $this->lat,
            'lng' => $this->lng,
            'is_primary' => $this->is_primary,
            'source' => $this->source,
            'notes' => $this->notes,
            'default_cable_type' => $this->default_cable_type,
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
