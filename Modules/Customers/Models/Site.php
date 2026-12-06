<?php

namespace Modules\Customers\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Customers\Database\Factories\SiteFactory;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * Standort eines Kunden (Gebäude bzw. Anschrift). Darunter folgt später die Location-Hierarchie
 * (Gebäude → Raum → Rack). Cybertools kennt nur eine Anschrift je Kunde: Der Standard-Standort
 * wird daraus angelegt (source = customer_address), weitere Standorte pflegt Portflow selbst.
 */
class Site extends Model
{
    use HasFactory, HasUuids, LogsActivity;

    public const SOURCE_MANUAL = 'manual';

    public const SOURCE_CUSTOMER_ADDRESS = 'customer_address';

    public const ADDRESS_FIELDS = ['street', 'address_addition', 'zip_code', 'city', 'country', 'lat', 'lng'];

    protected $fillable = [
        'customer_id', 'name', 'street', 'address_addition', 'zip_code', 'city', 'country', 'lat', 'lng',
        'is_primary', 'source', 'notes', 'default_cable_type',
    ];

    protected function casts(): array
    {
        return [
            'is_primary' => 'boolean',
            'lat' => 'float',
            'lng' => 'float',
        ];
    }

    protected static function newFactory(): SiteFactory
    {
        return SiteFactory::new();
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logFillable()->logOnlyDirty()->dontSubmitEmptyLogs();
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }
}
