<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Modules\Customers\Models\Customer;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;
use Spatie\Permission\Traits\HasRoles;

/**
 * Mitarbeiter von Cyberzone. Anmeldung über FreeIPA (ldap_guid gesetzt) oder lokal (Notfall-Admin).
 * Kunden sind keine Benutzer.
 */
class User extends Authenticatable implements HasLocalePreference
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, HasRoles, LogsActivity, Notifiable;

    protected $fillable = [
        'username',
        'name',
        'email',
        'password',
        'is_active',
        'is_local_login_allowed',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'is_local_login_allowed' => 'boolean',
            'preferences' => 'array',
        ];
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['username', 'name', 'email', 'is_active', 'is_local_login_allowed'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }

    /** Kunden, die dem Benutzer ausdrücklich zugeordnet sind (nur relevant ohne „customers.view-all“) */
    public function customers(): BelongsToMany
    {
        return $this->belongsToMany(Customer::class, 'customer_user')->withTimestamps();
    }

    public function isLdapUser(): bool
    {
        return $this->ldap_guid !== null;
    }

    /** Sieht der Benutzer alle Kunden oder nur die zugeordneten? */
    public function seesAllCustomers(): bool
    {
        return $this->can('customers.view-all');
    }

    /** Sprache für Mails und Telegram (#11); null = Standardsprache */
    public function preferredLocale(): ?string
    {
        return $this->preferences()['locale'] ?? null;
    }

    /** Einstellungen der Oberfläche mit Standardwerten */
    public function preferences(): array
    {
        return array_replace(['theme' => 'dark', 'timezone' => null, 'columns' => [], 'expert' => false, 'locale' => null], $this->preferences ?? []);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }
}
