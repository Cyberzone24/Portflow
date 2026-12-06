<?php

namespace Modules\Network\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Network\Models\Concerns\BelongsToCustomer;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class Vlan extends Model
{
    use BelongsToCustomer, HasUuids, LogsActivity;

    protected $fillable = ['customer_id', 'site_id', 'vid', 'name', 'description', 'color', 'source', 'external_id'];

    protected function casts(): array
    {
        return ['vid' => 'integer'];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logFillable()->logOnlyDirty()->dontSubmitEmptyLogs()->useLogName('network');
    }

    public function ipRanges(): HasMany
    {
        return $this->hasMany(IpRange::class);
    }
}
