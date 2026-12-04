<?php

namespace Modules\Customers\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Modules\Customers\Models\Customer;

/** @extends Factory<Customer> */
class CustomerFactory extends Factory
{
    protected $model = Customer::class;

    public function definition(): array
    {
        return [
            'customer_number' => (string) fake()->unique()->numberBetween(10000, 99999),
            'name' => fake()->company(),
            'is_active' => true,
            'street' => fake()->streetAddress(),
            'zip_code' => fake()->postcode(),
            'city' => fake()->city(),
            'country' => 'DE',
            'source' => Customer::SOURCE_LOCAL,
        ];
    }

    public function fromCybertools(?int $id = null): static
    {
        return $this->state(fn () => [
            'source' => Customer::SOURCE_CYBERTOOLS,
            'cybertools_id' => $id ?? fake()->unique()->numberBetween(1, 100000),
        ]);
    }
}
