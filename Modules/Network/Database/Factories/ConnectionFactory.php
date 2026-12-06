<?php

namespace Modules\Network\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Network\Models\Connection;
use Modules\Network\Models\DevicePort;

/** @extends Factory<Connection> */
class ConnectionFactory extends Factory
{
    protected $model = Connection::class;

    public function definition(): array
    {
        return ['cable_type' => 'Cat 6a'];
    }

    public function between(DevicePort $a, DevicePort $b, bool $expected = false): static
    {
        return $this->state(fn () => [
            'customer_id' => $a->device->customer_id,
            ($expected ? 'expected_port_a_id' : 'port_a_id') => $a->id,
            ($expected ? 'expected_port_b_id' : 'port_b_id') => $b->id,
        ]);
    }
}
