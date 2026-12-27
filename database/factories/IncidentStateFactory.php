<?php

namespace Database\Factories;

use App\Models\Endpoint;
use App\Models\IncidentState;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<IncidentState>
 */
class IncidentStateFactory extends Factory
{
    protected $model = IncidentState::class;

    public function definition(): array
    {
        return [
            'endpoint_id' => Endpoint::factory(),
            'currently_open' => false,
            'generation' => 0,
            'opened_at' => null,
            'last_problem_category' => null,
            'closed_at' => null,
        ];
    }
}
