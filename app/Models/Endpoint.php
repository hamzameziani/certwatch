<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\EndpointFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * @property int $id
 * @property int $user_id
 * @property string|null $label
 * @property string $hostname
 * @property int $port
 * @property int $check_interval_minutes
 * @property bool $enabled
 * @property CarbonImmutable $next_check_at
 * @property CarbonImmutable|null $last_checked_at
 * @property int|null $latest_check_id
 * @property array<int, string> $tags
 * @property string|null $notes
 */
class Endpoint extends Model
{
    /** @use HasFactory<EndpointFactory> */
    use HasFactory;

    protected $fillable = [
        'user_id',
        'label',
        'hostname',
        'port',
        'check_interval_minutes',
        'enabled',
        'next_check_at',
        'last_checked_at',
        'latest_check_id',
        'tags',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'port' => 'integer',
            'check_interval_minutes' => 'integer',
            'enabled' => 'boolean',
            'next_check_at' => 'immutable_datetime',
            'last_checked_at' => 'immutable_datetime',
            'latest_check_id' => 'integer',
            'tags' => 'array',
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
     * @return BelongsTo<CheckResult, $this>
     */
    public function latestCheck(): BelongsTo
    {
        return $this->belongsTo(CheckResult::class, 'latest_check_id');
    }

    /**
     * @return HasMany<CheckRun, $this>
     */
    public function checkRuns(): HasMany
    {
        return $this->hasMany(CheckRun::class);
    }

    /**
     * @return HasMany<CheckResult, $this>
     */
    public function results(): HasMany
    {
        return $this->hasMany(CheckResult::class);
    }

    /**
     * @return HasMany<AlertDelivery, $this>
     */
    public function alertDeliveries(): HasMany
    {
        return $this->hasMany(AlertDelivery::class);
    }

    /**
     * @return HasMany<ThresholdState, $this>
     */
    public function thresholdStates(): HasMany
    {
        return $this->hasMany(ThresholdState::class);
    }

    /**
     * @return HasOne<IncidentState, $this>
     */
    public function incidentState(): HasOne
    {
        return $this->hasOne(IncidentState::class);
    }

    public function displayName(): string
    {
        return filled($this->label) ? $this->label : $this->target();
    }

    public function target(): string
    {
        return $this->hostname.':'.$this->port;
    }

    /**
     * @return list<string>
     */
    public function normalizedTags(): array
    {
        return array_values(array_filter(
            $this->tags,
            static fn (string $tag): bool => $tag !== '',
        ));
    }

    public function hasTag(string $tag): bool
    {
        return in_array(mb_strtolower($tag), $this->normalizedTags(), true);
    }

    /**
     * A result is stale after max(2 x interval, 2 hours).
     */
    public function staleAfterSeconds(): int
    {
        return max(2 * $this->check_interval_minutes * 60, (int) config('certwatch.stale_minimum_seconds', 7200));
    }
}
