<?php

namespace Modules\Automation\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Network\Models\Concerns\BelongsToCustomer;
use Modules\Network\Models\Device;

/** Gesicherter Konfigurationsstand eines Geräts (#53); neue Version nur bei Änderung */
class DeviceConfig extends Model
{
    use BelongsToCustomer, HasUuids;

    protected $fillable = ['customer_id', 'device_id', 'sensor_job_id', 'content', 'hash', 'size', 'lines', 'added', 'removed', 'fetched_at', 'last_seen_at'];

    protected $hidden = ['content'];

    protected function casts(): array
    {
        return ['content' => 'encrypted', 'fetched_at' => 'datetime', 'last_seen_at' => 'datetime', 'size' => 'integer', 'lines' => 'integer',
            'added' => 'integer', 'removed' => 'integer'];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    public function previous(): ?self
    {
        return self::query()->where('device_id', $this->device_id)
            ->where(fn ($q) => $q->where('fetched_at', '<', $this->fetched_at)->orWhere(fn ($q) => $q->where('fetched_at', $this->fetched_at)->where('id', '<', $this->id)))
            ->newest()->first();
    }

    /** Neueste zuerst; bei gleicher Sekunde entscheidet die zeitlich sortierte UUIDv7 */
    public function scopeNewest($query)
    {
        return $query->orderByDesc('fetched_at')->orderByDesc('id');
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id, 'device_id' => $this->device_id, 'size' => $this->size, 'lines' => $this->lines,
            'added' => $this->added, 'removed' => $this->removed, 'hash' => $this->hash,
            'fetched_at' => $this->fetched_at?->toIso8601String(), 'last_seen_at' => $this->last_seen_at?->toIso8601String(),
        ];
    }
}
