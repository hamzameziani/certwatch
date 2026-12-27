<?php

namespace App\Models;

use App\Enums\CheckRunState;
use App\Enums\CheckTrigger;
use Carbon\CarbonImmutable;
use Database\Factories\CheckRunFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * @property int $id
 * @property int $endpoint_id
 * @property int|null $requested_by
 * @property CheckTrigger $trigger
 * @property CheckRunState $state
 * @property CarbonImmutable|null $scheduled_for
 * @property string $dispatch_key
 * @property CarbonImmutable|null $queued_at
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $completed_at
 * @property string|null $error_category
 * @property string|null $error_message
 * @property int $attempt_count
 */
class CheckRun extends Model
{
    /** @use HasFactory<CheckRunFactory> */
    use HasFactory;

    protected $fillable = [
        'endpoint_id',
        'requested_by',
        'trigger',
        'state',
        'scheduled_for',
        'dispatch_key',
        'queued_at',
        'started_at',
        'completed_at',
        'error_category',
        'error_message',
        'attempt_count',
    ];

    protected function casts(): array
    {
        return [
            'trigger' => CheckTrigger::class,
            'state' => CheckRunState::class,
            'scheduled_for' => 'immutable_datetime',
            'queued_at' => 'immutable_datetime',
            'started_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
            'attempt_count' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Endpoint, $this>
     */
    public function endpoint(): BelongsTo
    {
        return $this->belongsTo(Endpoint::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /**
     * @return HasOne<CheckResult, $this>
     */
    public function result(): HasOne
    {
        return $this->hasOne(CheckResult::class);
    }

    public function isActive(): bool
    {
        return $this->state->isActive();
    }
}
