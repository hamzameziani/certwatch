<?php

namespace App\Models;

use App\Enums\DeliveryState;
use App\Enums\NotificationType;
use Carbon\CarbonImmutable;
use Database\Factories\AlertDeliveryFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $user_id
 * @property int $endpoint_id
 * @property int|null $check_result_id
 * @property NotificationType $notification_type
 * @property int|null $incident_generation
 * @property string|null $fingerprint
 * @property int|null $threshold_days
 * @property string $deduplication_key
 * @property DeliveryState $state
 * @property int $attempt_count
 * @property string|null $last_error_safe
 * @property CarbonImmutable|null $reserved_at
 * @property CarbonImmutable|null $sent_at
 * @property CarbonImmutable|null $resolved_at
 * @property int|null $resolved_by
 * @property string|null $resolution_note
 */
class AlertDelivery extends Model
{
    /** @use HasFactory<AlertDeliveryFactory> */
    use HasFactory;

    protected $fillable = [
        'user_id',
        'endpoint_id',
        'check_result_id',
        'notification_type',
        'incident_generation',
        'fingerprint',
        'threshold_days',
        'deduplication_key',
        'state',
        'attempt_count',
        'last_error_safe',
        'reserved_at',
        'sent_at',
        'resolved_at',
        'resolved_by',
        'resolution_note',
    ];

    protected function casts(): array
    {
        return [
            'notification_type' => NotificationType::class,
            'state' => DeliveryState::class,
            'incident_generation' => 'integer',
            'threshold_days' => 'integer',
            'attempt_count' => 'integer',
            'reserved_at' => 'immutable_datetime',
            'sent_at' => 'immutable_datetime',
            'resolved_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Endpoint, $this>
     */
    public function endpoint(): BelongsTo
    {
        return $this->belongsTo(Endpoint::class);
    }

    /**
     * @return BelongsTo<CheckResult, $this>
     */
    public function checkResult(): BelongsTo
    {
        return $this->belongsTo(CheckResult::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function resolvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    /**
     * Human readable state including transport-only semantics for "sent".
     */
    public function stateLabel(): string
    {
        return $this->state->label();
    }
}
