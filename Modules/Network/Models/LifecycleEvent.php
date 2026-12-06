<?php

namespace Modules\Network\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LifecycleEvent extends Model
{
    protected $table = 'device_lifecycle_events';

    public const EVENTS = [
        'purchased' => 'Gekauft', 'installed' => 'In Betrieb genommen', 'warranty_end' => 'Garantieende',
        'end_of_sale' => 'End of Sale', 'end_of_support' => 'End of Support', 'replaced' => 'Ersetzt',
        'retired' => 'Außer Betrieb', 'other' => 'Sonstiges',
    ];

    protected $fillable = ['device_id', 'event', 'date', 'note'];

    protected function casts(): array
    {
        return ['date' => 'date'];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }
}
