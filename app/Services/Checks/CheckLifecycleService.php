<?php

namespace App\Services\Checks;

use App\Contracts\Clock;
use App\Enums\CheckRunState;
use App\Enums\CheckTrigger;
use App\Enums\NetworkOutcome;
use App\Enums\ObservationOutcome;
use App\Enums\VerificationOutcome;
use App\Jobs\DeliverAlertJob;
use App\Jobs\RunCheckJob;
use App\Models\CheckResult;
use App\Models\CheckRun;
use App\Models\Endpoint;
use App\Models\User;
use App\Services\Alerts\AlertDecisionService;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Reservation, claiming and idempotent finalization of check runs.
 */
class CheckLifecycleService
{
    public function __construct(
        private readonly AlertDecisionService $alerts,
        private readonly Clock $clock,
    ) {}

    /**
     * Atomically reserve due endpoints in a bounded batch and create queued runs.
     *
     * @return Collection<int, CheckRun>
     */
    public function reserveScheduled(?CarbonImmutable $now = null, ?int $batch = null): Collection
    {
        $now ??= $this->clock->now();
        $batch ??= (int) config('certwatch.scheduler.batch', 50);
        $batch = max(1, $batch);

        /** @var Collection<int, CheckRun> $runs */
        $runs = DB::transaction(function () use ($now, $batch): Collection {
            $endpoints = Endpoint::query()
                ->where('enabled', true)
                ->where('next_check_at', '<=', $now)
                ->whereNotExists(function ($query): void {
                    $query->select(DB::raw('1'))
                        ->from('check_runs')
                        ->whereColumn('check_runs.endpoint_id', 'endpoints.id')
                        ->whereIn('state', ['queued', 'running']);
                })
                ->orderBy('next_check_at')
                ->orderBy('id')
                ->limit($batch)
                ->lock('for update skip locked')
                ->get();

            $created = collect();

            foreach ($endpoints as $endpoint) {
                $run = CheckRun::query()->create([
                    'endpoint_id' => $endpoint->id,
                    'requested_by' => null,
                    'trigger' => CheckTrigger::Scheduled,
                    'state' => CheckRunState::Queued,
                    'scheduled_for' => $now,
                    'dispatch_key' => sprintf('scheduled:%d:%s', $endpoint->id, $now->format('YmdHis')),
                    'queued_at' => $now,
                    'attempt_count' => 0,
                ]);

                $endpoint->next_check_at = $now->addMinutes($endpoint->check_interval_minutes);
                $endpoint->save();

                $created->push($run);
            }

            return $created;
        });

        foreach ($runs as $run) {
            $this->dispatchRun($run);
        }

        return $runs;
    }

    /**
     * Request a manual check, reusing an existing active run when present.
     *
     * @return array{run: CheckRun|null, created: bool}
     */
    public function requestManual(Endpoint $endpoint, User $user, ?CarbonImmutable $now = null): array
    {
        $now ??= $this->clock->now();

        try {
            $result = DB::transaction(function () use ($endpoint, $user, $now): array {
                $locked = Endpoint::query()->whereKey($endpoint->id)->lockForUpdate()->first();
                $run = null;
                $created = false;

                if ($locked) {
                    $run = CheckRun::query()
                        ->where('endpoint_id', $locked->id)
                        ->whereIn('state', ['queued', 'running'])
                        ->first();

                    if (! $run) {
                        $run = CheckRun::query()->create([
                            'endpoint_id' => $locked->id,
                            'requested_by' => $user->id,
                            'trigger' => CheckTrigger::Manual,
                            'state' => CheckRunState::Queued,
                            'scheduled_for' => $now,
                            'dispatch_key' => 'manual:'.Str::uuid()->toString(),
                            'queued_at' => $now,
                            'attempt_count' => 0,
                        ]);

                        $created = true;
                    }
                }

                return ['run' => $run, 'created' => $created];
            });
        } catch (UniqueConstraintViolationException) {
            $active = CheckRun::query()
                ->where('endpoint_id', $endpoint->id)
                ->whereIn('state', ['queued', 'running'])
                ->first();

            return ['run' => $active, 'created' => false];
        }

        if ($result['created'] && $result['run'] !== null) {
            $this->dispatchRun($result['run']);
        }

        return $result;
    }

    /**
     * Claim a queued (or stale running) run for execution by this worker.
     */
    public function claimRun(int $runId, ?CarbonImmutable $now = null): ?CheckRun
    {
        $now ??= $this->clock->now();

        return DB::transaction(function () use ($runId, $now): ?CheckRun {
            $run = CheckRun::query()->whereKey($runId)->lockForUpdate()->first();

            if (! $run || ! $run->state->isActive()) {
                return null;
            }

            $lease = (int) config('certwatch.check_lease_seconds', 120);

            if ($run->state === CheckRunState::Running && $run->started_at !== null && $run->started_at->greaterThan($now->subSeconds($lease))) {
                return null;
            }

            if ($run->attempt_count >= (int) config('certwatch.max_check_attempts', 3)) {
                return null;
            }

            $run->state = CheckRunState::Running;
            $run->started_at = $now;
            $run->attempt_count = $run->attempt_count + 1;
            $run->error_category = null;
            $run->error_message = null;
            $run->save();

            return $run;
        });
    }

    /**
     * Persist a completed check result, update the projection when newest, and
     * evaluate alert decisions in one transaction. Dispatches deliveries after commit.
     */
    public function finalizeSuccess(int $runId, CheckOutcome $outcome, ?CarbonImmutable $now = null): ?CheckResult
    {
        $now ??= $this->clock->now();

        /** @var array{0: ?CheckResult, 1: list<int>} $final */
        $final = DB::transaction(function () use ($runId, $outcome, $now): array {
            $run = CheckRun::query()->whereKey($runId)->lockForUpdate()->first();

            if (! $run || $run->state !== CheckRunState::Running) {
                return [null, []];
            }

            $endpoint = Endpoint::query()->whereKey($run->endpoint_id)->lockForUpdate()->first();

            if (! $endpoint) {
                $run->state = CheckRunState::Failed;
                $run->completed_at = $now;
                $run->error_category = 'endpoint_missing';
                $run->error_message = 'The endpoint no longer exists.';
                $run->save();

                return [null, []];
            }

            $result = CheckResult::query()->create(array_merge(
                $outcome->toResultAttributes($run->id, $endpoint->id),
                $this->certificateChangeAttributes($endpoint, $outcome),
            ));

            $run->state = CheckRunState::Completed;
            $run->completed_at = $now;
            $run->error_category = $outcome->errorCategory;
            $run->error_message = $outcome->safeErrorMessage;
            $run->save();

            $applied = $this->applyProjection($endpoint, $result);
            $deliveryIds = $applied ? $this->alerts->evaluate($endpoint, $result, $now) : [];

            return [$result, $deliveryIds];
        });

        foreach ($final[1] as $deliveryId) {
            $this->dispatchDelivery($deliveryId);
        }

        return $final[0];
    }

    /**
     * Finalize an active run as completed with a synthetic internal-failure result.
     */
    public function finalizeInternalFailure(int $runId, string $safeMessage, ?CarbonImmutable $now = null): ?CheckResult
    {
        $now ??= $this->clock->now();

        $outcome = new CheckOutcome(
            observedAt: $now,
            contactedIp: null,
            networkOutcome: NetworkOutcome::Internal,
            verificationOutcome: VerificationOutcome::NotAttempted,
            observationOutcome: ObservationOutcome::NotAttempted,
            errorCategory: 'internal_error',
            safeErrorMessage: mb_substr($safeMessage, 0, 480),
        );

        /** @var array{0: ?CheckResult, 1: list<int>} $final */
        $final = DB::transaction(function () use ($runId, $outcome, $now): array {
            $run = CheckRun::query()->whereKey($runId)->lockForUpdate()->first();

            if (! $run || ! $run->state->isActive()) {
                return [null, []];
            }

            $endpoint = Endpoint::query()->whereKey($run->endpoint_id)->lockForUpdate()->first();

            if (! $endpoint) {
                $run->state = CheckRunState::Failed;
                $run->completed_at = $now;
                $run->error_category = 'endpoint_missing';
                $run->error_message = 'The endpoint no longer exists.';
                $run->save();

                return [null, []];
            }

            $result = CheckResult::query()->create(array_merge(
                $outcome->toResultAttributes($run->id, $endpoint->id),
                $this->certificateChangeAttributes($endpoint, $outcome),
            ));

            $run->state = CheckRunState::Completed;
            $run->completed_at = $now;
            $run->error_category = $outcome->errorCategory;
            $run->error_message = $outcome->safeErrorMessage;
            $run->save();

            $applied = $this->applyProjection($endpoint, $result);
            $deliveryIds = $applied ? $this->alerts->evaluate($endpoint, $result, $now) : [];

            return [$result, $deliveryIds];
        });

        foreach ($final[1] as $deliveryId) {
            $this->dispatchDelivery($deliveryId);
        }

        return $final[0];
    }

    /**
     * Compare the captured leaf fingerprint with the last previously observed
     * leaf for this endpoint. Failed checks without a fingerprint never reset
     * the comparison baseline.
     *
     * @return array{previous_leaf_fingerprint_sha256: string|null, certificate_changed: bool}
     */
    private function certificateChangeAttributes(Endpoint $endpoint, CheckOutcome $outcome): array
    {
        $fingerprint = $outcome->leafFingerprintSha256;

        if (! is_string($fingerprint) || $fingerprint === '') {
            return [
                'previous_leaf_fingerprint_sha256' => null,
                'certificate_changed' => false,
            ];
        }

        $previous = CheckResult::query()
            ->where('endpoint_id', $endpoint->id)
            ->whereNotNull('leaf_fingerprint_sha256')
            ->where('leaf_fingerprint_sha256', '!=', '')
            ->where('observed_at', '<=', $outcome->observedAt)
            ->orderByDesc('observed_at')
            ->orderByDesc('id')
            ->value('leaf_fingerprint_sha256');

        if (! is_string($previous) || $previous === '' || hash_equals($previous, $fingerprint)) {
            return [
                'previous_leaf_fingerprint_sha256' => null,
                'certificate_changed' => false,
            ];
        }

        return [
            'previous_leaf_fingerprint_sha256' => $previous,
            'certificate_changed' => true,
        ];
    }

    /**
     * Return a running run to the queue after a retryable internal failure.
     */
    public function releaseForRetry(int $runId, string $category, string $safeMessage, ?CarbonImmutable $now = null): void
    {
        $now ??= $this->clock->now();

        DB::transaction(function () use ($runId, $category, $safeMessage, $now): void {
            $run = CheckRun::query()->whereKey($runId)->lockForUpdate()->first();

            if (! $run || $run->state !== CheckRunState::Running) {
                return;
            }

            $run->state = CheckRunState::Queued;
            $run->started_at = null;
            $run->queued_at = $now;
            $run->error_category = $category;
            $run->error_message = mb_substr($safeMessage, 0, 480);
            $run->save();
        });
    }

    /**
     * Mark an active run as failed without creating a result (abandoned).
     */
    public function markAbandoned(int $runId, string $category, string $safeMessage, ?CarbonImmutable $now = null): void
    {
        $now ??= $this->clock->now();

        DB::transaction(function () use ($runId, $category, $safeMessage, $now): void {
            $run = CheckRun::query()->whereKey($runId)->lockForUpdate()->first();

            if (! $run || ! $run->state->isActive()) {
                return;
            }

            $run->state = CheckRunState::Failed;
            $run->completed_at = $now;
            $run->error_category = $category;
            $run->error_message = mb_substr($safeMessage, 0, 480);
            $run->save();
        });
    }

    public function dispatchRun(CheckRun $run): void
    {
        RunCheckJob::dispatch($run->id)->onQueue((string) config('queue.connections.redis.queue', 'certwatch-queue'));
    }

    public function dispatchDelivery(int $deliveryId): void
    {
        DeliverAlertJob::dispatch($deliveryId)->onQueue((string) config('queue.connections.redis.queue', 'certwatch-queue'));
    }

    /**
     * Re-dispatch queued runs that were never picked up and recover stale running claims.
     *
     * @return array{redispatched: int, recovered: int, failed: int}
     */
    public function recoverRuns(?CarbonImmutable $now = null): array
    {
        $now ??= $this->clock->now();
        $lease = (int) config('certwatch.check_lease_seconds', 120);
        $grace = (int) config('certwatch.scheduler.queued_dispatch_grace_seconds', 120);
        $maxAttempts = (int) config('certwatch.max_check_attempts', 3);
        $batch = max(1, (int) config('certwatch.scheduler.batch', 50));

        $stats = ['redispatched' => 0, 'recovered' => 0, 'failed' => 0];

        $staleRunning = CheckRun::query()
            ->where('state', CheckRunState::Running)
            ->where('started_at', '<', $now->subSeconds($lease))
            ->orderBy('id')
            ->limit($batch)
            ->get();

        foreach ($staleRunning as $run) {
            if ($run->attempt_count >= $maxAttempts) {
                $this->finalizeInternalFailure($run->id, 'The check worker stopped responding and recovery attempts are exhausted.', $now);
                $stats['failed']++;
            } else {
                $this->releaseForRetry($run->id, 'worker_lost', 'The previous check attempt was interrupted; it has been re-queued.', $now);
                $fresh = $run->fresh();
                if ($fresh) {
                    $this->dispatchRun($fresh);
                    $stats['recovered']++;
                }
            }
        }

        $undispatched = CheckRun::query()
            ->where('state', CheckRunState::Queued)
            ->where('queued_at', '<', $now->subSeconds($grace))
            ->orderBy('id')
            ->limit($batch)
            ->get();

        foreach ($undispatched as $run) {
            $this->dispatchRun($run);
            $stats['redispatched']++;
        }

        return $stats;
    }

    private function applyProjection(Endpoint $endpoint, CheckResult $result): bool
    {
        $latest = $endpoint->latest_check_id !== null
            ? CheckResult::query()->find($endpoint->latest_check_id)
            : null;

        $isNewer = $latest === null
            || $result->observed_at->greaterThan($latest->observed_at)
            || ($result->observed_at->equalTo($latest->observed_at) && $result->id > $latest->id);

        if (! $isNewer) {
            return false;
        }

        $endpoint->latest_check_id = $result->id;
        $endpoint->last_checked_at = $result->observed_at;

        // Advance the schedule from the newest completed observation (never
        // backwards), so a manual check replaces the due scheduled check and a
        // failed check still waits a full interval before the next attempt.
        $nextCheckAt = $result->observed_at->addMinutes($endpoint->check_interval_minutes);

        if ($nextCheckAt->greaterThan($endpoint->next_check_at)) {
            $endpoint->next_check_at = $nextCheckAt;
        }

        $endpoint->save();

        return true;
    }
}
