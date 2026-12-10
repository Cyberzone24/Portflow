<?php

namespace Modules\Network\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Customers\Models\Customer;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/** Eigenes Feld (#59): Definition je Objektart, global (customer_id null) oder für einen Kunden */
class CustomField extends Model
{
    use HasUuids, LogsActivity;

    public const ENTITIES = ['device' => 'Gerät', 'location' => 'Ort', 'port' => 'Port', 'connection' => 'Verbindung'];

    public const TYPES = ['text' => 'Text', 'number' => 'Zahl', 'date' => 'Datum', 'select' => 'Auswahl', 'url' => 'Link', 'bool' => 'Ja/Nein'];

    protected $fillable = ['customer_id', 'entity', 'key', 'label', 'type', 'options', 'required', 'show_in_list', 'sort', 'description'];

    protected function casts(): array
    {
        return ['options' => 'array', 'required' => 'boolean', 'show_in_list' => 'boolean', 'sort' => 'integer'];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logFillable()->logOnlyDirty()->dontSubmitEmptyLogs()->useLogName('network');
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id, 'customer_id' => $this->customer_id, 'scope' => $this->customer_id ? 'customer' : 'global',
            'entity' => $this->entity, 'key' => $this->key, 'label' => $this->label, 'type' => $this->type, 'options' => $this->options ?? [],
            'required' => $this->required, 'show_in_list' => $this->show_in_list, 'sort' => $this->sort, 'description' => $this->description,
        ];
    }
}
