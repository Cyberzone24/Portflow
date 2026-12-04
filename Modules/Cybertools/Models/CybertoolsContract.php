<?php

namespace Modules\Cybertools\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Customers\Models\Customer;

/** Wartungsvertrag aus Cybertools (nur Spiegel, wird dort gepflegt) */
class CybertoolsContract extends Model
{
    public $incrementing = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'features' => 'array',
            'sla' => 'array',
            'starts_on' => 'date',
            'ends_on' => 'date',
            'remote_updated_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * Aktiv an einem Tag – dieselbe Regel wie Contract::isActiveOn() in Cybertools. Wird lokal berechnet,
     * weil „active_today“ sich mit dem Datum ändert, ohne dass sich updated_at ändert.
     */
    public function isActiveOn(CarbonInterface $date): bool
    {
        return $this->deleted_at === null
            && $this->status === 'active'
            && $this->starts_on !== null && $this->starts_on->lte($date)
            && ($this->ends_on === null || $this->ends_on->gte($date->copy()->startOfDay()));
    }

    public function scopeNotDeleted(Builder $query): Builder
    {
        return $query->whereNull('deleted_at');
    }
}
