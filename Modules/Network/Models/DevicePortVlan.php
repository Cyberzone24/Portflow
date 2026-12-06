<?php

namespace Modules\Network\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** VLAN am Port. is_expected = Soll, sonst beobachteter Ist-Wert. tagged=false = untagged/PVID. */
class DevicePortVlan extends Model
{
    protected $fillable = ['device_port_id', 'vlan', 'tagged', 'is_expected'];

    protected function casts(): array
    {
        return ['vlan' => 'integer', 'tagged' => 'boolean', 'is_expected' => 'boolean'];
    }

    public function port(): BelongsTo
    {
        return $this->belongsTo(DevicePort::class, 'device_port_id');
    }
}
