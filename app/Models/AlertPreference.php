<?php

namespace App\Models;

use Database\Factories\AlertPreferenceFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $user_id
 * @property array<int, int> $expiry_threshold_days
 * @property bool $incident_alerts_enabled
 * @property bool $recovery_alerts_enabled
 * @property bool $certificate_change_alerts_enabled
 */
class AlertPreference extends Model
{
    /** @use HasFactory<AlertPreferenceFactory> */
    use HasFactory;

    protected $fillable = [
        'user_id',
        'expiry_threshold_days',
        'incident_alerts_enabled',
        'recovery_alerts_enabled',
        'certificate_change_alerts_enabled',
    ];

    protected function casts(): array
    {
        return [
            'expiry_threshold_days' => 'array',
            'incident_alerts_enabled' => 'boolean',
            'recovery_alerts_enabled' => 'boolean',
            'certificate_change_alerts_enabled' => 'boolean',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function defaults(): array
    {
        return [
            'expiry_threshold_days' => config('certwatch.default_thresholds', [30, 14, 7, 1]),
            'incident_alerts_enabled' => true,
            'recovery_alerts_enabled' => true,
            'certificate_change_alerts_enabled' => true,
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
     * Normalized ascending thresholds.
     *
     * @return array<int, int>
     */
    public function normalizedThresholds(): array
    {
        $values = array_values(array_unique(array_map('intval', $this->expiry_threshold_days ?? [])));
        sort($values);

        return $values;
    }

    public function largestThreshold(): ?int
    {
        $values = $this->normalizedThresholds();

        return $values === [] ? null : max($values);
    }
}
