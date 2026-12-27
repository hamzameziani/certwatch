<?php

namespace App\Models;

use App\Enums\NetworkOutcome;
use App\Enums\ObservationOutcome;
use App\Enums\VerificationOutcome;
use Carbon\CarbonImmutable;
use Database\Factories\CheckResultFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * Immutable record of one completed check attempt.
 *
 * @property int $id
 * @property int $check_run_id
 * @property int $endpoint_id
 * @property CarbonImmutable $observed_at
 * @property string|null $contacted_ip
 * @property NetworkOutcome $network_outcome
 * @property VerificationOutcome $verification_outcome
 * @property ObservationOutcome $observation_outcome
 * @property string|null $error_category
 * @property string|null $safe_error_message
 * @property string|null $leaf_fingerprint_sha256
 * @property string|null $subject
 * @property string|null $issuer
 * @property string|null $serial
 * @property array<int, string>|null $san_dns_names
 * @property CarbonImmutable|null $valid_from
 * @property CarbonImmutable|null $valid_until
 * @property string|null $tls_protocol
 * @property array<string, mixed>|null $chain_details
 * @property CarbonImmutable $created_at
 */
class CheckResult extends Model
{
    /** @use HasFactory<CheckResultFactory> */
    use HasFactory;

    public $timestamps = false;

    protected $fillable = [
        'check_run_id',
        'endpoint_id',
        'observed_at',
        'contacted_ip',
        'network_outcome',
        'verification_outcome',
        'observation_outcome',
        'error_category',
        'safe_error_message',
        'leaf_fingerprint_sha256',
        'subject',
        'issuer',
        'serial',
        'san_dns_names',
        'valid_from',
        'valid_until',
        'tls_protocol',
        'chain_details',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'observed_at' => 'immutable_datetime',
            'valid_from' => 'immutable_datetime',
            'valid_until' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'network_outcome' => NetworkOutcome::class,
            'verification_outcome' => VerificationOutcome::class,
            'observation_outcome' => ObservationOutcome::class,
            'san_dns_names' => 'array',
            'chain_details' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::updating(static function (): never {
            throw new LogicException('Check results are immutable and cannot be updated.');
        });
    }

    /**
     * @return BelongsTo<CheckRun, $this>
     */
    public function checkRun(): BelongsTo
    {
        return $this->belongsTo(CheckRun::class);
    }

    /**
     * @return BelongsTo<Endpoint, $this>
     */
    public function endpoint(): BelongsTo
    {
        return $this->belongsTo(Endpoint::class);
    }

    /**
     * @return HasMany<AlertDelivery, $this>
     */
    public function alertDeliveries(): HasMany
    {
        return $this->hasMany(AlertDelivery::class);
    }

    public function isVerified(): bool
    {
        return $this->verification_outcome === VerificationOutcome::Verified;
    }

    public function hasCoherentDates(): bool
    {
        return $this->valid_from !== null
            && $this->valid_until !== null
            && $this->valid_from->lessThanOrEqualTo($this->valid_until);
    }
}
