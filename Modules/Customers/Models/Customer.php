<?php

namespace Modules\Customers\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;
use Modules\Customers\Database\Factories\CustomerFactory;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * Kunde (Mandant). Alle Netzwerkdaten hängen über Standorte an genau einem Kunden.
 */
class Customer extends Model
{
    use HasFactory, HasUuids, LogsActivity;

    public const SOURCE_LOCAL = 'local';

    public const SOURCE_CYBERTOOLS = 'cybertools';

    /** Felder, die bei Cybertools-Kunden nur in Cybertools gepflegt werden */
    public const MASTER_FIELDS = [
        'customer_number', 'name', 'is_active', 'email', 'phone', 'website',
        'street', 'address_addition', 'zip_code', 'city', 'country', 'lat', 'lng',
    ];

    protected $fillable = [
        'customer_number', 'name', 'is_active', 'email', 'phone', 'website',
        'street', 'address_addition', 'zip_code', 'city', 'country', 'lat', 'lng',
        'source', 'cybertools_id', 'cybertools_url', 'features', 'cybertools_synced_at',
        'documentation_link_pushed_at', 'archived_at',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'features' => 'array',
            'lat' => 'float',
            'lng' => 'float',
            'cybertools_id' => 'integer',
            'cybertools_synced_at' => 'datetime',
            'documentation_link_pushed_at' => 'datetime',
            'archived_at' => 'datetime',
        ];
    }

    protected static function newFactory(): CustomerFactory
    {
        return CustomerFactory::new();
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logFillable()->logExcept(['cybertools_synced_at'])->logOnlyDirty()->dontSubmitEmptyLogs();
    }

    public function sites(): HasMany
    {
        return $this->hasMany(Site::class)->orderByDesc('is_primary')->orderBy('name');
    }

    public function primarySite(): HasOne
    {
        return $this->hasOne(Site::class)->where('is_primary', true);
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'customer_user')->withTimestamps();
    }

    public function isFromCybertools(): bool
    {
        return $this->source === self::SOURCE_CYBERTOOLS;
    }

    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }

    /** Leistungsmerkmal aus einem aktiven Vertrag vorhanden? (z. B. „vulnerability_scan“) */
    public function hasFeature(string $feature): bool
    {
        return in_array($feature, $this->features ?? [], true);
    }

    /** Kunden, die der Benutzer sehen darf */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if ($user->seesAllCustomers()) {
            return $query;
        }

        return $query->whereIn('id', $user->customers()->select('customers.id'));
    }

    public function scopeSearch(Builder $query, ?string $term): Builder
    {
        $term = trim((string) $term);
        if ($term === '') {
            return $query;
        }
        $like = '%'.mb_strtolower($term).'%';

        return $query->where(fn ($q) => $q
            ->whereRaw('lower(name) like ?', [$like])
            ->orWhereRaw('lower(customer_number) like ?', [$like])
            ->orWhereRaw('lower(city) like ?', [$like]));
    }

    /** Route-Parameter: UUID oder Kundennummer */
    public function resolveRouteBinding($value, $field = null): ?self
    {
        if ($field) {
            return parent::resolveRouteBinding($value, $field);
        }

        return static::query()
            ->when(
                Str::isUuid($value),
                fn ($q) => $q->whereKey($value),
                fn ($q) => $q->where('customer_number', $value),
            )
            ->firstOrFail();
    }
}
