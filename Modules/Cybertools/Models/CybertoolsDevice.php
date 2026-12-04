<?php

namespace Modules\Cybertools\Models;

use App\Support\Mac;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Customers\Models\Customer;

/** Inventargerät aus Cybertools (nur Spiegel) */
class CybertoolsDevice extends Model
{
    public $incrementing = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'mac_addresses' => 'array',
            'purchase_date' => 'date',
            'deploy_date' => 'date',
            'manufacturer_warranty_until' => 'date',
            'warranty_until' => 'date',
            'remote_updated_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** Gerät über MAC (beliebige Schreibweise) finden */
    public function scopeWithMac(Builder $query, string $mac): Builder
    {
        $normalized = Mac::normalize($mac) ?? '__none__';

        return $query->whereIn('id', fn ($q) => $q->select('cybertools_device_id')->from('cybertools_device_macs')->where('mac', $normalized));
    }

    public function scopeNotDeleted(Builder $query): Builder
    {
        return $query->whereNull('deleted_at');
    }
}
