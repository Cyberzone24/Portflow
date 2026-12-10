<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Tageswerte je Kunde (#20); pro Tag eine Zeile, der letzte Stand des Tages gewinnt */
class CustomerStat extends Model
{
    protected $fillable = ['customer_id', 'day', 'metrics'];

    protected function casts(): array
    {
        // day bleibt Text (Y-m-d), damit der Abgleich je Tag auf SQLite und Postgres gleich funktioniert
        return ['metrics' => 'array'];
    }
}
