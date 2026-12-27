<?php

namespace Database\Factories;

use App\Enums\DeliveryState;
use App\Enums\NotificationType;
use App\Models\AlertDelivery;
use App\Models\Endpoint;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<AlertDelivery>
 */
class AlertDeliveryFactory extends Factory
{
    protected $model = AlertDelivery::class;

    public function definition(): array
    {
        return [
            'user_id' => null,
            'endpoint_id' => Endpoint::factory(),
            'check_result_id' => null,
            'notification_type' => NotificationType::Threshold,
            'incident_generation' => null,
            'fingerprint' => hash('sha256', fake()->unique()->uuid()),
            'threshold_days' => 14,
            'deduplication_key' => 'test:'.Str::uuid()->toString(),
            'state' => DeliveryState::Pending,
            'attempt_count' => 0,
            'last_error_safe' => null,
            'reserved_at' => null,
            'sent_at' => null,
            'resolved_at' => null,
            'resolved_by' => null,
            'resolution_note' => null,
        ];
    }

    /**
     * Default the delivery owner to the endpoint owner unless explicitly given.
     */
    public function configure(): static
    {
        return $this->afterMaking(function (AlertDelivery $delivery): void {
            if ($delivery->getAttribute('user_id') === null) {
                $delivery->user_id = Endpoint::query()->findOrFail($delivery->endpoint_id)->user_id;
            }
        });
    }
}
