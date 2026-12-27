<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $endpoint_id
 * @property bool $currently_open
 * @property int $generation
 * @property CarbonImmutable|null $opened_at
 * @property string|null $last_problem_category
 * @property CarbonImmutable|null $closed_at
 */
class IncidentState extends Model
{
    protected $table = 'incident_state';

    protected $fillable = [
        'endpoint_id',
        'currently_open',
        'generation',
        'opened_at',
        'last_problem_category',
        'closed_at',
    ];

    protected function casts(): array
    {
        return [
            'currently_open' => 'boolean',
            'generation' => 'integer',
            'opened_at' => 'immutable_datetime',
            'closed_at' => 'immutable_datetime',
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
