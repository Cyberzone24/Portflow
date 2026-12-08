<?php

namespace Modules\Sensors\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;
use Modules\Customers\Models\Customer;
use Modules\Customers\Models\Site;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * Sensor beim Kunden (customer_id gesetzt) oder lokaler Sensor des Masters (customer_id null).
 * Tokens liegen nur als SHA-256 vor; Klartext gibt es einmalig bei Enrollment bzw. Rotation.
 */
class Sensor extends Model
{
    use HasUuids, LogsActivity;

    public const TOKEN_PREFIX = 'pfs_';

    public const ENROLLMENT_PREFIX = 'pfe_';

    protected $fillable = ['customer_id', 'site_id', 'name', 'version', 'hostname', 'platform', 'capabilities', 'last_seen_at', 'last_ip'];

    protected $hidden = ['token_hash', 'enrollment_hash'];

    protected function casts(): array
    {
        return [
            'capabilities' => 'array', 'enrollment_expires_at' => 'datetime', 'enrolled_at' => 'datetime',
            'revoked_at' => 'datetime', 'last_seen_at' => 'datetime',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logOnly(['name', 'site_id', 'enrolled_at', 'revoked_at'])->logOnlyDirty()->dontSubmitEmptyLogs()->useLogName('sensors');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function isLocal(): bool
    {
        return $this->customer_id === null;
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    /** online, offline, pending (wartet auf Enrollment), revoked */
    public function state(): string
    {
        return match (true) {
            $this->isRevoked() => 'revoked',
            ! $this->enrolled_at => 'pending',
            $this->last_seen_at && $this->last_seen_at->gt(now()->subSeconds((int) config('sensors.offline_after_seconds', 180))) => 'online',
            default => 'offline',
        };
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /** Neues Enrollment-Token (24 h). Ein bestehendes Sensor-Token bleibt gültig, bis neu eingeschrieben wird. */
    public function issueEnrollmentToken(): string
    {
        $token = self::ENROLLMENT_PREFIX.Str::random(40);
        $this->forceFill([
            'enrollment_hash' => self::hash($token),
            'enrollment_expires_at' => now()->addHours((int) config('sensors.enrollment_hours', 24)),
            'revoked_at' => null,
        ])->save();

        return $token;
    }

    /** Sensor-Token ausstellen (Enrollment oder Rotation); das alte wird sofort ungültig */
    public function issueToken(): string
    {
        $token = self::TOKEN_PREFIX.Str::random(48);
        $this->forceFill(['token_hash' => self::hash($token), 'token_hint' => substr($token, -4)])->save();

        return $token;
    }

    public function revoke(): void
    {
        $this->forceFill(['revoked_at' => now(), 'token_hash' => null, 'enrollment_hash' => null, 'enrollment_expires_at' => null])->save();
    }

    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return $user->seesAllCustomers() ? $query : $query->whereIn('customer_id', $user->customers()->select('customers.id'));
    }
}
