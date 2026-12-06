<?php

namespace Modules\Network\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Network\Models\Concerns\BelongsToCustomer;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class IpRange extends Model
{
    use BelongsToCustomer, HasUuids, LogsActivity;

    protected $fillable = [
        'customer_id', 'site_id', 'vlan_id', 'name', 'cidr', 'gateway', 'dns_servers', 'dns_zone',
        'dhcp_server', 'dhcp_start', 'dhcp_end', 'source', 'external_id',
    ];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logFillable()->logOnlyDirty()->dontSubmitEmptyLogs()->useLogName('network');
    }

    public function vlan(): BelongsTo
    {
        return $this->belongsTo(Vlan::class);
    }
}
