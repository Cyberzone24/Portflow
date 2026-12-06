<?php

namespace Modules\Network\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Customers\Models\Site;
use Modules\Network\Models\Location;

/** @extends Factory<Location> */
class LocationFactory extends Factory
{
    protected $model = Location::class;

    public function definition(): array
    {
        return ['site_id' => Site::factory(), 'type' => Location::ROOM, 'name' => 'Raum '.fake()->unique()->numberBetween(1, 99999)];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (Location $l) {
            $l->customer_id ??= Site::find($l->site_id)?->customer_id;
        });
    }

    public function type(string $type, ?Location $parent = null): static
    {
        return $this->state(fn () => array_filter([
            'type' => $type,
            'parent_id' => $parent?->id,
            'site_id' => $parent?->site_id,
            'customer_id' => $parent?->customer_id,
        ]));
    }
}
