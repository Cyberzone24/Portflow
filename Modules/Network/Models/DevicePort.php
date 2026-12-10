<?php

namespace Modules\Network\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Customers\Models\Customer;
use Modules\Network\Database\Factories\DevicePortFactory;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class DevicePort extends Model
{
    use HasFactory, HasUuids, LogsActivity;

    /** Felder, die nur bewusst geändert werden (Doku/Soll) */
    public const DOCUMENTED_FIELDS = [
        'name', 'sort', 'type', 'status', 'coupling', 'poe', 'description',
        'expected_speed', 'expected_ip', 'expected_hostname', 'expected_dhcp', 'custom',
    ];

    /** Ist-Felder, die nur Abgleich/Scan schreibt */
    public const OBSERVED_FIELDS = [
        'mac_address', 'speed', 'ip', 'hostname', 'dhcp', 'observed_name', 'oper_status', 'admin_status',
        'poe_power_w', 'poe_status', 'last_active_on', 'observed_at', 'external_id',
    ];

    protected $fillable = [
        'device_id', ...self::DOCUMENTED_FIELDS, ...self::OBSERVED_FIELDS,
    ];

    protected function casts(): array
    {
        return [
            'sort' => 'integer', 'coupling' => 'boolean', 'poe' => 'boolean',
            'speed' => 'integer', 'expected_speed' => 'integer', 'dhcp' => 'boolean', 'expected_dhcp' => 'boolean',
            'poe_power_w' => 'float', 'last_active_on' => 'date', 'observed_at' => 'datetime', 'custom' => 'json:unicode',
        ];
    }

    protected static function newFactory(): DevicePortFactory
    {
        return DevicePortFactory::new();
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logOnly(self::DOCUMENTED_FIELDS)->logOnlyDirty()->dontSubmitEmptyLogs()->useLogName('network');
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    public function vlans(): HasMany
    {
        return $this->hasMany(DevicePortVlan::class)->orderBy('vlan');
    }

    public function neighbors(): HasMany
    {
        return $this->hasMany(DevicePortNeighbor::class)->orderByDesc('last_seen_at');
    }

    public function nodes(): HasMany
    {
        return $this->hasMany(DevicePortNode::class)->orderByDesc('last_seen_at');
    }

    public function owningCustomer(): Customer
    {
        return $this->device->customer;
    }

    /** Port reicht durch (Kupplung am Port oder Gerät ist Durchreiche) */
    public function isPassthrough(): bool
    {
        return $this->coupling || $this->device->isPassthrough();
    }

    /** Alle Verbindungen, an denen der Port (Ist oder Soll) beteiligt ist */
    public function connectionsQuery()
    {
        return Connection::query()->where(fn ($q) => $q
            ->where('port_a_id', $this->id)->orWhere('port_b_id', $this->id)
            ->orWhere('expected_port_a_id', $this->id)->orWhere('expected_port_b_id', $this->id));
    }

    public function hasExpectedConfig(): bool
    {
        return $this->expected_speed !== null || filled($this->expected_ip) || filled($this->expected_hostname)
            || $this->expected_dhcp !== null || $this->vlans->contains('is_expected', true);
    }
}
