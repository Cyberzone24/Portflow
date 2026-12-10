<?php

namespace Modules\Network\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Network\Database\Factories\ConnectionFactory;
use Modules\Network\Models\Concerns\BelongsToCustomer;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * Kabel zwischen zwei Ports. Ist-Enden (port_a/b) = dokumentierte physische Verbindung,
 * Soll-Enden (expected_port_a/b) = Planung. Leer auf beiden Seiten = verwaist.
 */
class Connection extends Model
{
    use BelongsToCustomer, HasFactory, HasUuids, LogsActivity;

    protected $fillable = [
        'customer_id', 'port_a_id', 'port_b_id', 'expected_port_a_id', 'expected_port_b_id',
        'cable_name', 'cable_type', 'length_m', 'crossover', 'speed', 'group', 'status', 'source', 'description', 'custom',
    ];

    protected function casts(): array
    {
        return ['length_m' => 'float', 'crossover' => 'boolean', 'speed' => 'integer', 'custom' => 'json:unicode'];
    }

    protected static function newFactory(): ConnectionFactory
    {
        return ConnectionFactory::new();
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logFillable()->logOnlyDirty()->dontSubmitEmptyLogs()->useLogName('network');
    }

    public function portA(): BelongsTo
    {
        return $this->belongsTo(DevicePort::class, 'port_a_id');
    }

    public function portB(): BelongsTo
    {
        return $this->belongsTo(DevicePort::class, 'port_b_id');
    }

    public function expectedPortA(): BelongsTo
    {
        return $this->belongsTo(DevicePort::class, 'expected_port_a_id');
    }

    public function expectedPortB(): BelongsTo
    {
        return $this->belongsTo(DevicePort::class, 'expected_port_b_id');
    }

    /** Enden für Trace: Ist, bei leerem Ist (und preferExpected) Soll — wie DEV prefer_expected */
    public function ends(bool $preferExpected = true): array
    {
        $a = $this->port_a_id;
        $b = $this->port_b_id;
        if ($preferExpected && ! $a && ! $b) {
            return [$this->expected_port_a_id, $this->expected_port_b_id];
        }

        return [$a, $b];
    }

    public function otherEnd(string $portId, bool $preferExpected = true): ?string
    {
        [$a, $b] = $this->ends($preferExpected);

        return match ($portId) {
            $a => $b,
            $b => $a,
            default => null,
        };
    }

    public function involvesPort(string $portId): bool
    {
        return in_array($portId, [$this->port_a_id, $this->port_b_id, $this->expected_port_a_id, $this->expected_port_b_id], true);
    }
}
