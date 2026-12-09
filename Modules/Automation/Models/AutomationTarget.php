<?php

namespace Modules\Automation\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Network\Models\Concerns\BelongsToCustomer;
use Modules\Network\Models\Device;
use Modules\Sensors\Models\Sensor;
use Modules\Sensors\Models\SensorJob;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/** SSH-Zugang eines Geräts; Passwort, Schlüssel und Passphrase verschlüsselt, nie in Ausgaben oder im Änderungsprotokoll */
class AutomationTarget extends Model
{
    use BelongsToCustomer, HasUuids, LogsActivity;

    public const SECRETS = ['password', 'private_key', 'passphrase'];

    protected $fillable = [
        'customer_id', 'device_id', 'sensor_id', 'host', 'port', 'profile', 'username', 'password', 'private_key', 'passphrase',
        'host_key', 'strategy', 'save', 'backup',
    ];

    protected $hidden = self::SECRETS;

    protected function casts(): array
    {
        return [
            'password' => 'encrypted', 'private_key' => 'encrypted', 'passphrase' => 'encrypted',
            'port' => 'integer', 'save' => 'boolean', 'last_run_at' => 'datetime', 'backup' => 'boolean', 'backup_at' => 'datetime',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logOnly(['device_id', 'sensor_id', 'host', 'port', 'profile', 'username', 'host_key', 'strategy', 'save', 'backup'])
            ->logOnlyDirty()->dontSubmitEmptyLogs()->useLogName('network');
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    public function sensor(): BelongsTo
    {
        return $this->belongsTo(Sensor::class);
    }

    public function lastJob(): BelongsTo
    {
        return $this->belongsTo(SensorJob::class, 'last_job_id');
    }

    public function backupJob(): BelongsTo
    {
        return $this->belongsTo(SensorJob::class, 'backup_job_id');
    }

    public function address(): ?string
    {
        return $this->host ?: $this->device?->mgmt_ip;
    }

    public function strategy(): string
    {
        return $this->strategy ?: (string) config('automation.default_strategy', 'stop');
    }

    public function authMethod(): string
    {
        return $this->private_key ? 'key' : 'password';
    }

    /** Zugangsdaten für den Sensor (nur bei der Abholung des Jobs) */
    public function credentials(): array
    {
        return $this->private_key
            ? array_filter(['private_key' => $this->private_key, 'passphrase' => $this->passphrase], fn ($v) => $v !== null && $v !== '')
            : ['password' => (string) $this->password];
    }
}
