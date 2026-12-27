<?php

namespace App\Models;

use App\Enums\ThresholdRecordState;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Per endpoint + certificate fingerprint + threshold state.
 *
 * @property int $id
 * @property int $endpoint_id
 * @property string $fingerprint_sha256
 * @property int $threshold_days
 * @property ThresholdRecordState $state
 */
class ThresholdState extends Model
{
    protected $table = 'threshold_state';

    protected $fillable = [
        'endpoint_id',
        'fingerprint_sha256',
        'threshold_days',
        'state',
    ];

    protected function casts(): array
    {
        return [
            'threshold_days' => 'integer',
            'state' => ThresholdRecordState::class,
        ];
    }

    /**
     * @return BelongsTo<Endpoint, $this>
     */
    public function endpoint(): BelongsTo
    {
        return $this->belongsTo(Endpoint::class);
    }
}
