<?php

namespace Modules\Customers\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CustomerResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'customer_number' => $this->customer_number,
            'name' => $this->name,
            'is_active' => $this->is_active,
            'email' => $this->email,
            'phone' => $this->phone,
            'website' => $this->website,
            'address' => [
                'street' => $this->street,
                'addition' => $this->address_addition,
                'zip_code' => $this->zip_code,
                'city' => $this->city,
                'country' => $this->country,
                'lat' => $this->lat,
                'lng' => $this->lng,
            ],
            'source' => $this->source,
            'cybertools' => $this->cybertools_id ? [
                'id' => $this->cybertools_id,
                'url' => $this->cybertools_url,
                'synced_at' => $this->cybertools_synced_at?->toIso8601String(),
            ] : null,
            'features' => $this->features ?? [],
            'archived_at' => $this->archived_at?->toIso8601String(),
            'sites_count' => $this->whenCounted('sites'),
            'sites' => SiteResource::collection($this->whenLoaded('sites')),
            'can' => [
                'update' => $request->user()?->can('update', $this->resource) ?? false,
                'manage_sites' => $request->user()?->can('manageSites', $this->resource) ?? false,
            ],
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
