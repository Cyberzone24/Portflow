<?php

namespace Modules\Network\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Customers\Models\Site;
use Modules\Network\Database\Factories\DeviceFactory;
use Modules\Network\Models\Concerns\BelongsToCustomer;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class Device extends Model
{
    use BelongsToCustomer, HasFactory, HasUuids, LogsActivity;

    /** Phase einer USV/PDU bzw. eines Geräts ohne dokumentiertes Stromkabel; 3P = dreiphasig */
    public const PHASES = ['L1', 'L2', 'L3', '3P'];

    protected $fillable = [
        'customer_id', 'site_id', 'location_id', 'expected_location_id', 'name', 'type', 'status',
        'manufacturer', 'model', 'serial', 'asset_tag', 'mac_address', 'mgmt_ip', 'firmware',
        'rack_position', 'rack_units', 'weight_kg', 'power_w', 'phase', 'stack_group', 'stack_unit', 'description',
        'source', 'external_id', 'cybertools_device_id', 'last_observed_at', 'custom',
    ];

    protected function casts(): array
    {
        return [
            'rack_position' => 'integer', 'rack_units' => 'integer', 'stack_unit' => 'integer',
            'weight_kg' => 'float', 'cybertools_device_id' => 'integer', 'last_observed_at' => 'datetime', 'custom' => 'json:unicode',
        ];
    }

    protected static function newFactory(): DeviceFactory
    {
        return DeviceFactory::new();
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logFillable()->logExcept(['last_observed_at'])->logOnlyDirty()->dontSubmitEmptyLogs()->useLogName('network');
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function expectedLocation(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'expected_location_id');
    }

    public function ports(): HasMany
    {
        return $this->hasMany(DevicePort::class)->orderBy('sort')->orderBy('name');
    }

    public function lifecycleEvents(): HasMany
    {
        return $this->hasMany(LifecycleEvent::class)->orderBy('date');
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(Attachment::class);
    }

    public function isPassthrough(): bool
    {
        return in_array($this->type, config('network.passthrough_types'), true);
    }

    public function isInfrastructure(): bool
    {
        return in_array($this->type, config('network.infrastructure_types'), true);
    }

    /** Stack-Mitglieder (inkl. sich selbst) */
    public function stackMembers(): Builder
    {
        return self::query()->where('customer_id', $this->customer_id)
            ->when($this->stack_group, fn ($q) => $q->where('stack_group', $this->stack_group), fn ($q) => $q->whereKey($this->id));
    }

    /** Stack-Unit aus Feld oder Name („-U2“, wie DEV) */
    public function unitNumber(): ?int
    {
        if ($this->stack_unit) {
            return $this->stack_unit;
        }

        return preg_match('/-\s*U(\d+)/i', $this->name, $m) ? (int) $m[1] : null;
    }

    public function scopeSearch(Builder $query, ?string $term): Builder
    {
        $term = trim((string) $term);
        if ($term === '') {
            return $query;
        }
        $like = '%'.mb_strtolower($term).'%';

        return $query->where(fn ($q) => $q->whereRaw('LOWER(name) LIKE ?', [$like])
            ->orWhereRaw('LOWER(COALESCE(serial, \'\')) LIKE ?', [$like])
            ->orWhereRaw('LOWER(COALESCE(model, \'\')) LIKE ?', [$like])
            ->orWhereRaw('LOWER(COALESCE(mac_address, \'\')) LIKE ?', [$like])
            ->orWhereRaw('COALESCE(mgmt_ip, \'\') LIKE ?', [$like])
            ->orWhereRaw('LOWER(COALESCE(CAST(custom AS TEXT), \'\')) LIKE ?', [$like]));
    }
}
