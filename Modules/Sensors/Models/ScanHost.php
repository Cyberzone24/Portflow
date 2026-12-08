<?php

namespace Modules\Sensors\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Network\Models\Device;

/** Bei einem Discovery-Scan gefundener Host (je Kunde und IP) */
class ScanHost extends Model
{
    public $timestamps = false;

    protected $fillable = ['customer_id', 'site_id', 'ip', 'mac_address', 'vendor', 'hostname', 'os', 'services', 'device_id', 'last_job_id', 'first_seen_at', 'last_seen_at'];

    protected function casts(): array
    {
        return ['services' => 'array', 'first_seen_at' => 'datetime', 'last_seen_at' => 'datetime'];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }
}
