<?php

namespace Modules\Cybertools\Models;

use Illuminate\Database\Eloquent\Model;

class SyncState extends Model
{
    protected $table = 'integration_sync_states';

    protected $primaryKey = 'key';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['key', 'cursor', 'last_started_at', 'last_finished_at', 'last_success_at', 'last_error', 'stats'];

    protected function casts(): array
    {
        return [
            'last_started_at' => 'datetime',
            'last_finished_at' => 'datetime',
            'last_success_at' => 'datetime',
            'stats' => 'array',
        ];
    }

    public static function for(string $key): self
    {
        return static::query()->firstOrNew(['key' => $key]);
    }
}
