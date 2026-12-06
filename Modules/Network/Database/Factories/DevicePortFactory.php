<?php

namespace Modules\Network\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Network\Models\Device;
use Modules\Network\Models\DevicePort;

/** @extends Factory<DevicePort> */
class DevicePortFactory extends Factory
{
    protected $model = DevicePort::class;

    public function definition(): array
    {
        return ['device_id' => Device::factory(), 'name' => (string) fake()->unique()->numberBetween(1, 99999)];
    }
}
