<?php

namespace App\Jobs;

use App\Contracts\Clock;
use App\Enums\CheckRunState;
use App\Models\CheckRun;
use App\Models\Endpoint;
use App\Services\Checks\CheckLifecycleService;
use App\Services\Checks\CheckRunner;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class RunCheckJob implements ShouldQueue
{
    use Queueable;

    public int $tries;

    public int $timeout;

    public function __construct(public readonly int $runId)
    {
        $this->tries = max(1, (int) config('certwatch.max_check_attempts', 3));
        $this->timeout = max(1, (int) config('certwatch.job_timeout', 45));
    }

    public function handle(CheckLifecycleService $lifecycle, CheckRunner $runner, Clock $clock): void
    {
        $correlationId = (string) Str::uuid();
        $run = CheckRun::query()->find($this->runId);

        if (! $run || ! $run->state->isActive()) {
            return;
        }

        if ($run->state === CheckRunState::Queued && $run->attempt_count >= $this->tries) {
            $lifecycle->finalizeInternalFailure($this->runId, 'The check failed repeatedly before completing.', $clock->now());

            return;
        }

        $claimed = $lifecycle->claimRun($this->runId, $clock->now());

        if (! $claimed) {
            return;
        }

        $endpoint = Endpoint::query()->find($claimed->endpoint_id);

        if (! $endpoint) {
            $lifecycle->markAbandoned($this->runId, 'endpoint_missing', 'The endpoint no longer exists.', $clock->now());

            return;
        }

        $startedAt = microtime(true);

        Log::info('check.started', [
            'endpoint_id' => $endpoint->id,
            'check_id' => $claimed->id,
            'attempt' => $claimed->attempt_count,
            'correlation_id' => $correlationId,
        ]);

        try {
            $outcome = $runner->run($endpoint);
            $result = $lifecycle->finalizeSuccess($this->runId, $outcome, $clock->now());

            Log::info('check.completed', [
                'endpoint_id' => $endpoint->id,
                'check_id' => $claimed->id,
                'result_id' => $result?->id,
                'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
                'category' => $outcome->errorCategory ?? 'ok',
                'network' => $outcome->networkOutcome->value,
                'verification' => $outcome->verificationOutcome->value,
                'observation' => $outcome->observationOutcome->value,
                'correlation_id' => $correlationId,
            ]);
        } catch (Throwable $e) {
            report($e);

            $fresh = $claimed->fresh();

            if (! $fresh || $fresh->state !== CheckRunState::Running) {
                return;
            }

            if ($fresh->attempt_count >= $this->tries) {
                $lifecycle->finalizeInternalFailure($this->runId, 'The check failed due to an internal error.', $clock->now());

                Log::error('check.failed', [
                    'endpoint_id' => $endpoint->id,
                    'check_id' => $claimed->id,
                    'attempt' => $fresh->attempt_count,
                    'category' => 'internal_error',
                    'correlation_id' => $correlationId,
                ]);

                return;
            }

            $lifecycle->releaseForRetry($this->runId, 'internal_error', 'The check attempt failed; it will be retried.', $clock->now());

            Log::warning('check.retry', [
                'endpoint_id' => $endpoint->id,
                'check_id' => $claimed->id,
                'attempt' => $fresh->attempt_count,
                'correlation_id' => $correlationId,
            ]);

            $this->release(15 * $fresh->attempt_count);
        }
    }

    public function failed(?Throwable $e): void
    {
        app(CheckLifecycleService::class)->finalizeInternalFailure(
            $this->runId,
            'The check job failed after its attempts were exhausted.',
        );
    }
}
