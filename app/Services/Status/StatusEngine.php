<?php

namespace App\Services\Status;

use App\Contracts\Clock;
use App\Enums\EndpointStatus;
use App\Enums\NetworkOutcome;
use App\Enums\ObservationOutcome;
use App\Enums\VerificationOutcome;
use App\Models\CheckResult;
use App\Models\Endpoint;
use Carbon\CarbonImmutable;

/**
 * Pure, clock-injected classification of endpoint status.
 *
 * Precedence: paused -> pending -> check_failed -> expired -> not_yet_valid ->
 * invalid -> expiring -> healthy. Freshness (stale) is tracked separately.
 */
class StatusEngine
{
    public function __construct(private readonly Clock $clock) {}

    /**
     * @param  array<int, int>  $thresholds
     */
    public function evaluate(Endpoint $endpoint, ?CheckResult $latest, array $thresholds, ?CarbonImmutable $now = null): StatusReport
    {
        $now ??= $this->clock->now();
        $thresholds = $this->normalizeThresholds($thresholds);
        $largest = $thresholds === [] ? null : max($thresholds);

        if (! $endpoint->enabled) {
            $status = EndpointStatus::Paused;
        } elseif ($latest === null) {
            $status = EndpointStatus::Pending;
        } else {
            $status = $this->classifyResult($latest, $thresholds, $now);
        }

        $stale = false;
        $staleAt = null;
        $remainingSeconds = null;
        $remainingDays = null;

        if ($latest !== null) {
            $staleAt = $latest->observed_at->addSeconds($endpoint->staleAfterSeconds());
            $stale = $now->greaterThan($staleAt);

            if ($latest->hasCoherentDates()) {
                $remainingSeconds = $latest->valid_until->getTimestamp() - $now->getTimestamp();
                $remainingDays = $remainingSeconds <= 0 ? 0 : (int) ceil($remainingSeconds / 86400);
            }
        }

        $explanation = $status->explanation();

        if ($stale) {
            $explanation .= ' This result is stale: no fresh check has completed within the expected window, so the current state is not confirmed.';
        }

        return new StatusReport(
            status: $status,
            stale: $stale,
            staleAt: $staleAt,
            remainingSeconds: $remainingSeconds,
            remainingDays: $remainingDays,
            largestThresholdDays: $largest,
            explanation: $explanation,
        );
    }

    /**
     * Classify a single result using the documented precedence.
     *
     * @param  array<int, int>  $thresholds  normalized ascending thresholds
     */
    public function classifyResult(CheckResult $result, array $thresholds, CarbonImmutable $now): EndpointStatus
    {
        if ($result->observation_outcome === ObservationOutcome::Inconsistent) {
            return EndpointStatus::CheckFailed;
        }

        if (in_array($result->network_outcome, [NetworkOutcome::DnsFailed, NetworkOutcome::Blocked, NetworkOutcome::Internal], true)) {
            return EndpointStatus::CheckFailed;
        }

        if ($result->observation_outcome !== ObservationOutcome::Captured) {
            return EndpointStatus::CheckFailed;
        }

        if (! $result->hasCoherentDates()) {
            return EndpointStatus::CheckFailed;
        }

        if ($result->valid_until->lessThanOrEqualTo($now)) {
            return EndpointStatus::Expired;
        }

        if ($result->valid_from->greaterThan($now)) {
            return EndpointStatus::NotYetValid;
        }

        if ($result->verification_outcome === VerificationOutcome::Verified) {
            $largest = $thresholds === [] ? null : max($thresholds);
            $remaining = $result->valid_until->getTimestamp() - $now->getTimestamp();

            if ($largest !== null && $remaining <= $largest * 86400) {
                return EndpointStatus::Expiring;
            }

            return EndpointStatus::Healthy;
        }

        if ($result->verification_outcome === VerificationOutcome::Failed) {
            return EndpointStatus::Invalid;
        }

        return EndpointStatus::CheckFailed;
    }

    /**
     * Normalized ascending positive unique thresholds.
     *
     * @param  array<int, mixed>  $thresholds
     * @return array<int, int>
     */
    public function normalizeThresholds(array $thresholds): array
    {
        $values = [];

        foreach ($thresholds as $value) {
            if (is_numeric($value) && (int) $value > 0) {
                $values[(int) $value] = (int) $value;
            }
        }

        sort($values);

        return $values;
    }

    /**
     * Format remaining days: ceil(positive seconds / 86400), 0 at or after expiry.
     */
    public function formatRemainingDays(?int $remainingSeconds): string
    {
        if ($remainingSeconds === null) {
            return 'Unknown';
        }

        if ($remainingSeconds <= 0) {
            return '0 days';
        }

        $days = (int) ceil($remainingSeconds / 86400);

        return $days === 1 ? '1 day' : $days.' days';
    }
}
