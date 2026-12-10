<?php

namespace Modules\Network\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ConnectionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $end = fn ($port) => $port ? ['id' => $port->id, 'name' => $port->name, 'device' => ['id' => $port->device->id, 'name' => $port->device->name, 'type' => $port->device->type]] : null;

        return [
            'id' => $this->id,
            'customer_id' => $this->customer_id,
            'a' => $end($this->portA),
            'b' => $end($this->portB),
            'expected_a' => $end($this->expectedPortA),
            'expected_b' => $end($this->expectedPortB),
            'cable_name' => $this->cable_name,
            'cable_type' => $this->cable_type,
            'length_m' => $this->length_m,
            'crossover' => $this->crossover,
            'speed' => $this->speed,
            'group' => $this->group,
            'status' => $this->status,
            'source' => $this->source,
            'description' => $this->description,
            // Eigene Felder (#59): immer ein Objekt, auch wenn leer
            'custom' => (object) ($this->custom ?? []),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
