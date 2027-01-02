<?php

namespace Database\Factories;

use App\Models\AlertPreference;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AlertPreference>
 */
class AlertPreferenceFactory extends Factory
{
    protected $model = AlertPreference::class;

    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'expiry_threshold_days' => [30, 14, 7, 1],
            'incident_alerts_enabled' => true,
            'recovery_alerts_enabled' => true,
            'certificate_change_alerts_enabled' => true,
        ];
    }
}
