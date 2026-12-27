<?php

namespace Database\Factories;

use App\Enums\CheckRunState;
use App\Enums\CheckTrigger;
use App\Models\CheckRun;
use App\Models\Endpoint;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<CheckRun>
 */
class CheckRunFactory extends Factory
{
    protected $model = CheckRun::class;

    public function definition(): array
    {
        return [
            'endpoint_id' => Endpoint::factory(),
            'requested_by' => null,
            'trigger' => CheckTrigger::Scheduled,
            'state' => CheckRunState::Queued,
            'scheduled_for' => now(),
            'dispatch_key' => 'test:'.Str::uuid()->toString(),
            'queued_at' => now(),
            'started_at' => null,
            'completed_at' => null,
            'error_category' => null,
            'error_message' => null,
            'attempt_count' => 0,
        ];
    }

    public function running(): static
    {
        return $this->state(fn () => [
            'state' => CheckRunState::Running,
            'started_at' => now(),
            'attempt_count' => 1,
        ]);
    }

    public function completed(): static
    {
        return $this->state(fn () => [
            'state' => CheckRunState::Completed,
            'started_at' => now(),
            'completed_at' => now(),
            'attempt_count' => 1,
        ]);
    }

    public function failed(): static
    {
        return $this->state(fn () => [
            'state' => CheckRunState::Failed,
            'completed_at' => now(),
        ]);
    }
}
