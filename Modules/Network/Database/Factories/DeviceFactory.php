<?php

namespace Modules\Network\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Customers\Models\Customer;
use Modules\Network\Models\Device;
use Modules\Network\Models\Location;

/** @extends Factory<Device> */
class DeviceFactory extends Factory
{
    protected $model = Device::class;

    public function definition(): array
    {
        return ['customer_id' => Customer::factory(), 'name' => 'dev-'.fake()->unique()->numberBetween(1, 999999), 'type' => 'switch'];
    }

    public function in(Location $location): static
    {
        return $this->state(fn () => ['customer_id' => $location->customer_id, 'site_id' => $location->site_id, 'location_id' => $location->id]);
    }

    public function type(string $type): static
    {
        return $this->state(fn () => ['type' => $type]);
    }

    /** Ports anlegen: Namen oder Anzahl (Port 1…n) */
    public function withPorts(array|int $ports): static
    {
        $names = is_int($ports) ? array_map(fn ($i) => (string) $i, range(1, $ports)) : $ports;

        return $this->afterCreating(function (Device $device) use ($names) {
            foreach (array_values($names) as $i => $name) {
                $device->ports()->create(['name' => $name, 'sort' => $i + 1]);
            }
        });
    }
}
