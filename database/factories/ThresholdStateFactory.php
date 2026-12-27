<?php

namespace Database\Factories;

use App\Enums\ThresholdRecordState;
use App\Models\Endpoint;
use App\Models\ThresholdState;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ThresholdState>
 */
class ThresholdStateFactory extends Factory
{
    protected $model = ThresholdState::class;

    public function definition(): array
    {
        return [
            'endpoint_id' => Endpoint::factory(),
            'fingerprint_sha256' => hash('sha256', fake()->unique()->uuid()),
            'threshold_days' => 14,
            'state' => ThresholdRecordState::Sent,
        ];
    }
}
