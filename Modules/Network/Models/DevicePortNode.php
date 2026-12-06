<?php

namespace Modules\Network\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Am Port beobachteter Teilnehmer (FDB/ARP bzw. Controller-Clients) */
class DevicePortNode extends Model
{
    public $timestamps = false;

    protected $fillable = ['device_port_id', 'mac_address', 'ip', 'hostname', 'vlan', 'source', 'first_seen_at', 'last_seen_at'];

    protected function casts(): array
    {
        return ['vlan' => 'integer', 'first_seen_at' => 'datetime', 'last_seen_at' => 'datetime'];
    }

    public function port(): BelongsTo
    {
        return $this->belongsTo(DevicePort::class, 'device_port_id');
    }
}
