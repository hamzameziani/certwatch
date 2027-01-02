<?php

namespace App\Services\Alerts;

use App\Contracts\Clock;
use App\Enums\DeliveryState;
use App\Enums\EndpointStatus;
use App\Enums\NotificationType;
use App\Enums\ThresholdRecordState;
use App\Enums\VerificationOutcome;
use App\Models\AlertDelivery;
use App\Models\AlertPreference;
use App\Models\CheckResult;
use App\Models\Endpoint;
use App\Models\IncidentState;
use App\Models\ThresholdState;
use App\Services\Status\StatusEngine;
use Carbon\CarbonImmutable;

/**
 * Evaluates expiry thresholds and incident transitions for a persisted result.
 *
 * Must be called inside the same database transaction that persists the result
 * and while the endpoint row is locked, so intents and state transitions are
 * atomic and deduplicated.
 */
class AlertDecisionService
{
    public function __construct(
        private readonly StatusEngine $status,
        private readonly Clock $clock,
    ) {}

    /**
     * @return list<int> IDs of newly created alert delivery intents
     */
    public function evaluate(Endpoint $endpoint, CheckResult $result, ?CarbonImmutable $now = null): array
    {
        $now ??= $this->clock->now();

        /** @var AlertPreference $prefs */
        $prefs = $endpoint->user->ensureAlertPreference();
        $thresholds = $this->status->normalizeThresholds($prefs->expiry_threshold_days ?? []);

        $report = $this->status->evaluate($endpoint, $result, $thresholds, $now);
        $created = [];

        if (
            $report->status->isVerifiedHealthy()
            && $result->verification_outcome === VerificationOutcome::Verified
            && $result->hasCoherentDates()
            && is_string($result->leaf_fingerprint_sha256)
            && $result->leaf_fingerprint_sha256 !== ''
        ) {
            $deliveryId = $this->evaluateThresholds($endpoint, $result, $thresholds, $now);

            if ($deliveryId !== null) {
                $created[] = $deliveryId;
            }
        }

        if ($report->status !== EndpointStatus::Paused && $report->status !== EndpointStatus::Pending) {
            $deliveryId = $this->evaluateIncident($endpoint, $result, $prefs, $report->status, $now);

            if ($deliveryId !== null) {
                $created[] = $deliveryId;
            }
        }

        if (
            $result->certificate_changed
            && $prefs->certificate_change_alerts_enabled
            && ! in_array($report->status, [EndpointStatus::Paused, EndpointStatus::Pending], true)
            && is_string($result->leaf_fingerprint_sha256)
            && $result->leaf_fingerprint_sha256 !== ''
        ) {
            $deliveryId = $this->createIntent(
                endpoint: $endpoint,
                result: $result,
                type: NotificationType::CertificateChange,
                now: $now,
                deduplicationKey: sprintf('certificate-change:%d:%d', $endpoint->id, $result->id),
                fingerprint: $result->leaf_fingerprint_sha256,
            );

            if ($deliveryId !== null) {
                $created[] = $deliveryId;
            }
        }

        return $created;
    }

    /**
     * @param  array<int, int>  $thresholds  normalized ascending thresholds
     */
    private function evaluateThresholds(Endpoint $endpoint, CheckResult $result, array $thresholds, CarbonImmutable $now): ?int
    {
        $fingerprint = $result->leaf_fingerprint_sha256;

        if (! is_string($fingerprint) || $fingerprint === '' || $thresholds === [] || $result->valid_until === null) {
            return null;
        }

        $remaining = $result->valid_until->getTimestamp() - $now->getTimestamp();

        if ($remaining <= 0) {
            return null;
        }

        $recorded = ThresholdState::query()
            ->where('endpoint_id', $endpoint->id)
            ->where('fingerprint_sha256', $fingerprint)
            ->pluck('threshold_days')
            ->map(static fn ($v): int => (int) $v)
            ->all();

        $mostUrgentRecorded = $recorded === [] ? null : min($recorded);

        $eligible = [];

        foreach ($thresholds as $n) {
            if (in_array($n, $recorded, true)) {
                continue;
            }

            if ($remaining > $n * 86400) {
                continue;
            }

            // A smaller (more urgent) threshold already recorded supersedes larger ones.
            if ($mostUrgentRecorded !== null && $n >= $mostUrgentRecorded) {
                continue;
            }

            $eligible[] = $n;
        }

        if ($eligible === []) {
            return null;
        }

        $chosen = min($eligible);

        ThresholdState::query()->firstOrCreate(
            [
                'endpoint_id' => $endpoint->id,
                'fingerprint_sha256' => $fingerprint,
                'threshold_days' => $chosen,
            ],
            ['state' => ThresholdRecordState::Sent],
        );

        foreach ($thresholds as $larger) {
            if ($larger > $chosen && ! in_array($larger, $recorded, true)) {
                ThresholdState::query()->firstOrCreate(
                    [
                        'endpoint_id' => $endpoint->id,
                        'fingerprint_sha256' => $fingerprint,
                        'threshold_days' => $larger,
                    ],
                    ['state' => ThresholdRecordState::Superseded],
                );
            }
        }

        return $this->createIntent(
            endpoint: $endpoint,
            result: $result,
            type: NotificationType::Threshold,
            now: $now,
            deduplicationKey: sprintf('threshold:%d:%s:%d', $endpoint->id, $fingerprint, $chosen),
            fingerprint: $fingerprint,
            thresholdDays: $chosen,
        );
    }

    private function evaluateIncident(Endpoint $endpoint, CheckResult $result, AlertPreference $prefs, EndpointStatus $status, CarbonImmutable $now): ?int
    {
        $incident = IncidentState::query()->where('endpoint_id', $endpoint->id)->lockForUpdate()->first();

        if (! $incident) {
            IncidentState::query()->firstOrCreate(
                ['endpoint_id' => $endpoint->id],
                ['currently_open' => false, 'generation' => 0],
            );

            $incident = IncidentState::query()->where('endpoint_id', $endpoint->id)->lockForUpdate()->firstOrFail();
        }

        if ($status->isProblem()) {
            if (! $incident->currently_open) {
                $incident->generation = $incident->generation + 1;
                $incident->currently_open = true;
                $incident->opened_at = $now;
                $incident->closed_at = null;
                $incident->last_problem_category = $status->value;
                $incident->save();

                if (! $prefs->incident_alerts_enabled) {
                    return null;
                }

                return $this->createIntent(
                    endpoint: $endpoint,
                    result: $result,
                    type: NotificationType::Incident,
                    now: $now,
                    deduplicationKey: sprintf('incident:%d:%d', $endpoint->id, $incident->generation),
                    incidentGeneration: $incident->generation,
                    fingerprint: $result->leaf_fingerprint_sha256,
                );
            }

            if ($incident->last_problem_category !== $status->value) {
                $incident->last_problem_category = $status->value;
                $incident->save();
            }

            return null;
        }

        if ($status->isVerifiedHealthy() && $incident->currently_open) {
            $generation = $incident->generation;
            $incident->currently_open = false;
            $incident->closed_at = $now;
            $incident->save();

            if (! $prefs->recovery_alerts_enabled) {
                return null;
            }

            return $this->createIntent(
                endpoint: $endpoint,
                result: $result,
                type: NotificationType::Recovery,
                now: $now,
                deduplicationKey: sprintf('recovery:%d:%d', $endpoint->id, $generation),
                incidentGeneration: $generation,
                fingerprint: $result->leaf_fingerprint_sha256,
            );
        }

        return null;
    }

    private function createIntent(
        Endpoint $endpoint,
        CheckResult $result,
        NotificationType $type,
        CarbonImmutable $now,
        string $deduplicationKey,
        ?int $incidentGeneration = null,
        ?string $fingerprint = null,
        ?int $thresholdDays = null,
    ): ?int {
        $delivery = AlertDelivery::query()->firstOrCreate(
            ['deduplication_key' => $deduplicationKey],
            [
                'user_id' => $endpoint->user_id,
                'endpoint_id' => $endpoint->id,
                'check_result_id' => $result->id,
                'notification_type' => $type,
                'incident_generation' => $incidentGeneration,
                'fingerprint' => $fingerprint,
                'threshold_days' => $thresholdDays,
                'state' => DeliveryState::Pending,
                'attempt_count' => 0,
            ],
        );

        return $delivery->wasRecentlyCreated ? $delivery->id : null;
    }
}
