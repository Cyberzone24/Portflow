<?php

namespace Modules\Snmp\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Network\Models\Concerns\BelongsToCustomer;
use Modules\Network\Models\Device;
use Modules\Sensors\Models\Sensor;
use Modules\Sensors\Models\SensorJob;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/** SNMP-Zugang eines Geräts; Community und Passwörter verschlüsselt, nie in Ausgaben oder im Änderungsprotokoll */
class SnmpTarget extends Model
{
    use BelongsToCustomer, HasUuids, LogsActivity;

    public const SECRETS = ['community', 'auth_password', 'priv_password'];

    public const AUTH_PROTOCOLS = ['MD5', 'SHA', 'SHA-224', 'SHA-256', 'SHA-384', 'SHA-512'];

    public const PRIV_PROTOCOLS = ['DES', 'AES', 'AES-192', 'AES-256'];

    protected $fillable = [
        'customer_id', 'device_id', 'sensor_id', 'host', 'port', 'version', 'community', 'username', 'auth_protocol', 'auth_password',
        'priv_protocol', 'priv_password', 'modules', 'interval_minutes', 'enabled',
    ];

    protected $hidden = self::SECRETS;

    protected function casts(): array
    {
        return [
            'community' => 'encrypted', 'auth_password' => 'encrypted', 'priv_password' => 'encrypted',
            'port' => 'integer', 'modules' => 'array', 'interval_minutes' => 'integer', 'enabled' => 'boolean',
            'last_poll_at' => 'datetime', 'last_stats' => 'array', 'counters' => 'array', 'snapshot' => 'array',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logOnly(['device_id', 'sensor_id', 'host', 'port', 'version', 'username', 'auth_protocol', 'priv_protocol', 'modules', 'interval_minutes', 'enabled'])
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

    /** Adresse für die Abfrage: eigene Angabe oder Management-IP des Geräts */
    public function address(): ?string
    {
        return $this->host ?: $this->device?->mgmt_ip;
    }

    public function intervalMinutes(): int
    {
        return max(5, $this->interval_minutes ?: (int) config('snmp.interval_minutes', 60));
    }

    public function isDue(): bool
    {
        return $this->enabled && (! $this->last_poll_at || $this->last_poll_at->lte(now()->subMinutes($this->intervalMinutes())));
    }

    /** Zugangsdaten für den Sensor (nur bei der Abholung des Jobs) */
    public function credentials(): array
    {
        return $this->version === '3'
            ? array_filter(['username' => $this->username, 'auth_protocol' => $this->auth_protocol, 'auth_password' => $this->auth_password,
                'priv_protocol' => $this->priv_protocol, 'priv_password' => $this->priv_password], fn ($v) => $v !== null && $v !== '')
            : ['community' => (string) $this->community];
    }

    public function securityLevel(): ?string
    {
        if ($this->version !== '3') {
            return null;
        }

        return $this->auth_password ? ($this->priv_password ? 'authPriv' : 'authNoPriv') : 'noAuthNoPriv';
    }
}
