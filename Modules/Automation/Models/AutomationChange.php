<?php

namespace Modules\Automation\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Network\Models\Concerns\BelongsToCustomer;
use Modules\Network\Models\Device;
use Modules\Network\Models\DevicePort;
use Modules\Sensors\Models\SensorJob;

/** Eine Änderung aus einer Vorlage: gerenderte Befehle, Rückbau, Ergebnis je Befehl */
class AutomationChange extends Model
{
    use BelongsToCustomer, HasUuids;

    public const STATUSES = [
        'pending' => 'vorgemerkt', 'queued' => 'beim Sensor', 'done' => 'ausgeführt', 'failed' => 'fehlgeschlagen',
        'skipped' => 'übersprungen', 'discarded' => 'verworfen', 'rolled_back' => 'zurückgebaut', 'rollback_failed' => 'Rückbau fehlgeschlagen',
        'cancelled' => 'entfernt',
    ];

    public const OPEN = ['pending', 'queued'];

    protected $fillable = [
        'customer_id', 'batch_id', 'batch_position', 'device_id', 'device_port_id', 'template', 'profile', 'variables', 'commands', 'rollback', 'status',
        'requested_by', 'executed_by', 'sensor_job_id', 'result', 'error', 'executed_at',
    ];

    protected function casts(): array
    {
        return ['variables' => 'array', 'commands' => 'array', 'rollback' => 'array', 'result' => 'array', 'executed_at' => 'datetime'];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    public function port(): BelongsTo
    {
        return $this->belongsTo(DevicePort::class, 'device_port_id');
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(AutomationBatch::class, 'batch_id');
    }

    public function job(): BelongsTo
    {
        return $this->belongsTo(SensorJob::class, 'sensor_job_id');
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function executor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'executed_by');
    }
}
