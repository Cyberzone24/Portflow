<?php

namespace Modules\Sensors\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Network\Models\Concerns\BelongsToCustomer;

/** Auftrag an einen Sensor; Parameter enthalten nie gespeicherte Zugangsdaten (die kommen erst bei der Abholung dazu) */
class SensorJob extends Model
{
    use BelongsToCustomer, HasUuids;

    public const TYPES = ['discovery' => 'Discovery (Hosts und offene Ports)', 'vulnerability' => 'Schwachstellen (Versionen, CVEs, Nuclei)'];

    /** Vertragsmerkmal aus Cybertools, ohne das der Job-Typ gesperrt ist */
    public const REQUIRED_FEATURE = ['discovery' => 'network_scan', 'vulnerability' => 'vulnerability_scan'];

    public const STATUSES = ['queued' => 'wartet', 'running' => 'läuft', 'done' => 'fertig', 'failed' => 'fehlgeschlagen', 'cancelled' => 'abgebrochen', 'expired' => 'verfallen'];

    protected $fillable = ['customer_id', 'site_id', 'sensor_id', 'type', 'status', 'params', 'result', 'error', 'requested_by', 'not_before', 'claimed_at', 'finished_at'];

    protected function casts(): array
    {
        return ['params' => 'array', 'result' => 'array', 'not_before' => 'datetime', 'claimed_at' => 'datetime', 'finished_at' => 'datetime'];
    }

    public function sensor(): BelongsTo
    {
        return $this->belongsTo(Sensor::class);
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function isOpen(): bool
    {
        return in_array($this->status, ['queued', 'running'], true);
    }
}
