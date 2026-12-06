<?php

namespace Modules\Network\Models\Concerns;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Customers\Models\Customer;

/** Kundenbindung (B-20): jede Abfrage für Benutzer läuft über visibleTo() */
trait BelongsToCustomer
{
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return $user->seesAllCustomers()
            ? $query
            : $query->whereIn($this->qualifyColumn('customer_id'), $user->customers()->select('customers.id'));
    }

    /** Kunde, an dem Rechte geprüft werden */
    public function owningCustomer(): Customer
    {
        return $this->customer;
    }
}
