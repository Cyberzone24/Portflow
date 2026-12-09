<?php

namespace Modules\Network\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/** Vorlage für neue Geräte, z. B. ein Switch-Modell mit seinen Ports. Gilt für alle Kunden. */
class DeviceTemplate extends Model
{
    use HasUuids, LogsActivity;

    protected $fillable = ['name', 'type', 'manufacturer', 'model', 'rack_units', 'weight_kg', 'ports', 'description', 'created_by'];

    protected function casts(): array
    {
        return ['ports' => 'array', 'rack_units' => 'integer', 'weight_kg' => 'float'];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logOnly(['name', 'type', 'manufacturer', 'model', 'rack_units'])->logOnlyDirty()->dontSubmitEmptyLogs()->useLogName('network');
    }

    /** Ports für Device::ports()->create() */
    public function portRows(): array
    {
        return array_map(fn ($p) => ['name' => $p['name'], 'type' => $p['type'] ?? 'rj45', 'poe' => (bool) ($p['poe'] ?? false)], $this->ports ?? []);
    }

    public function toApi(): array
    {
        return $this->only(['id', 'name', 'type', 'manufacturer', 'model', 'rack_units', 'weight_kg', 'description']) + [
            'ports' => $this->ports,
            'ports_count' => count($this->ports ?? []),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
