<?php

namespace Modules\Security\Models;

use Illuminate\Database\Eloquent\Model;

/** Protokoll eines Prüflaufs */
class CheckRun extends Model
{
    public $timestamps = false;

    protected $table = 'security_check_runs';

    protected $fillable = ['customer_id', 'trigger', 'user_id', 'started_at', 'finished_at', 'stats', 'error'];

    protected function casts(): array
    {
        return ['started_at' => 'datetime', 'finished_at' => 'datetime', 'stats' => 'array'];
    }
}
