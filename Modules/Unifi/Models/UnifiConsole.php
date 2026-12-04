<?php

namespace Modules\Unifi\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Customers\Models\Customer;
use Modules\Customers\Models\Site;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class UnifiConsole extends Model
{
    use HasUuids, LogsActivity;

    public const MODE_LOCAL = 'local';

    public const MODE_CLOUD = 'cloud';

    protected $fillable = ['customer_id', 'site_id', 'name', 'mode', 'base_url', 'console_id', 'network_path', 'api_key', 'verify_tls'];

    protected $hidden = ['api_key'];

    protected function casts(): array
    {
        return [
            'api_key' => 'encrypted',
            'verify_tls' => 'boolean',
            'last_probe_at' => 'datetime',
            'last_probe_summary' => 'array',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        // Schlüssel nie ins Änderungsprotokoll
        return LogOptions::defaults()->logOnly(['name', 'mode', 'base_url', 'console_id', 'verify_tls', 'site_id'])->logOnlyDirty()->dontSubmitEmptyLogs();
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }
}
