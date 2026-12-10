<?php

namespace Modules\Network\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Customers\Models\Site;
use Modules\Network\Database\Factories\LocationFactory;
use Modules\Network\Models\Concerns\BelongsToCustomer;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

/**
 * Ort innerhalb eines Standorts: Gebäude → Etage → Raum → Rack.
 * DEV kannte zusätzlich Region und Komplex; diese Ebenen sind jetzt Kunde und Standort.
 */
class Location extends Model
{
    use BelongsToCustomer, HasFactory, HasUuids, LogsActivity;

    public const BUILDING = 'building';

    public const FLOOR = 'floor';

    public const ROOM = 'room';

    public const RACK = 'rack';

    public const TYPES = [self::BUILDING => 'Gebäude', self::FLOOR => 'Etage', self::ROOM => 'Raum', self::RACK => 'Rack'];

    /** Erlaubte Elternebenen je Typ (null = direkt unter dem Standort) */
    public const ALLOWED_PARENTS = [
        self::BUILDING => [null],
        self::FLOOR => [self::BUILDING],
        self::ROOM => [null, self::BUILDING, self::FLOOR],
        self::RACK => [null, self::BUILDING, self::FLOOR, self::ROOM],
    ];

    protected $fillable = [
        'customer_id', 'site_id', 'parent_id', 'type', 'name', 'status', 'description',
        'rack_units', 'max_load_kg', 'floor_area_m2', 'width_cm', 'depth_cm', 'pos_x_cm', 'pos_y_cm', 'rotation', 'custom',
    ];

    protected function casts(): array
    {
        return ['rack_units' => 'integer', 'max_load_kg' => 'float', 'floor_area_m2' => 'float', 'width_cm' => 'integer', 'depth_cm' => 'integer', 'pos_x_cm' => 'integer', 'pos_y_cm' => 'integer', 'rotation' => 'integer', 'custom' => 'json:unicode'];
    }

    protected static function newFactory(): LocationFactory
    {
        return LocationFactory::new();
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logFillable()->logOnlyDirty()->dontSubmitEmptyLogs()->useLogName('network');
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('name');
    }

    public function devices(): HasMany
    {
        return $this->hasMany(Device::class);
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(Attachment::class);
    }

    /**
     * Kette vom Ort bis zur Wurzel (inkl. sich selbst), mit Zyklenschutz.
     *
     * @return list<Location>
     */
    public function ancestry(): array
    {
        $chain = [];
        $seen = [];
        for ($node = $this; $node && ! isset($seen[$node->id]) && count($chain) < 32; $node = $node->parent) {
            $seen[$node->id] = true;
            $chain[] = $node;
        }

        return $chain;
    }

    public function building(): ?Location
    {
        foreach ($this->ancestry() as $node) {
            if ($node->type === self::BUILDING) {
                return $node;
            }
        }

        return null;
    }

    /** Lesbarer Pfad, z. B. „Haus A / 1. OG / R 1.04“ */
    public function path(): string
    {
        return implode(' / ', array_map(fn (Location $l) => $l->name, array_reverse($this->ancestry())));
    }
}
