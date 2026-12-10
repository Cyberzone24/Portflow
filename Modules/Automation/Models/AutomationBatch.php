<?php

namespace Modules\Automation\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Network\Models\Concerns\BelongsToCustomer;

/** Rollout über mehrere Geräte: Änderungen je Gerät in einer Sitzung, Gerät für Gerät */
class AutomationBatch extends Model
{
    use BelongsToCustomer, HasUuids;

    public const STATUSES = [
        'pending' => 'vorbereitet', 'running' => 'läuft', 'stopped' => 'angehalten', 'done' => 'abgeschlossen',
        'partial' => 'mit Fehlern abgeschlossen', 'cancelled' => 'abgebrochen',
    ];

    /** Änderungsstatus, die als Fehler zählen (alles außer ausgeführt bzw. entfernt) */
    public const CHANGE_ERRORS = ['failed', 'skipped', 'discarded', 'rolled_back', 'rollback_failed'];

    protected $fillable = ['customer_id', 'name', 'steps', 'strategy', 'stop_on_error', 'status', 'requested_by', 'started_by', 'started_at', 'finished_at'];

    protected function casts(): array
    {
        return ['steps' => 'array', 'stop_on_error' => 'boolean', 'started_at' => 'datetime', 'finished_at' => 'datetime'];
    }

    public function changes(): HasMany
    {
        return $this->hasMany(AutomationChange::class, 'batch_id');
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function starter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'started_by');
    }
}
