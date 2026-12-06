<?php

namespace Modules\Network\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Beobachteter LLDP-Nachbar (Ist) */
class DevicePortNeighbor extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'device_port_id', 'remote_sys_name', 'remote_chassis_id', 'remote_port_id', 'remote_port_desc',
        'remote_mgmt_ip', 'source', 'first_seen_at', 'last_seen_at',
    ];

    protected function casts(): array
    {
        return ['first_seen_at' => 'datetime', 'last_seen_at' => 'datetime'];
    }

    public function port(): BelongsTo
    {
        return $this->belongsTo(DevicePort::class, 'device_port_id');
    }
}
