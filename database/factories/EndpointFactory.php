<?php

namespace Database\Factories;

use App\Models\Endpoint;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Endpoint>
 */
class EndpointFactory extends Factory
{
    protected $model = Endpoint::class;

    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'label' => null,
            'hostname' => 'host'.fake()->unique()->numerify('####').'.example.com',
            'port' => 443,
            'check_interval_minutes' => 60,
            'enabled' => true,
            'next_check_at' => now(),
            'last_checked_at' => null,
            'latest_check_id' => null,
            'tags' => [],
            'notes' => null,
        ];
    }

    public function disabled(): static
    {
        return $this->state(fn () => ['enabled' => false]);
    }
}
