<?php

namespace App\Services\Checks;

use App\Contracts\Clock;
use App\Models\Endpoint;
use App\Models\User;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Rate-limited manual "check now" requests.
 *
 * Manual checks share the same reservation and job pipeline as scheduled
 * checks; an active run is reused rather than duplicated.
 */
class ManualCheckService
{
    public function __construct(
        private readonly CheckLifecycleService $lifecycle,
        private readonly Clock $clock,
    ) {}

    public function request(Endpoint $endpoint, User $actor): ManualCheckOutcome
    {
        if (! $endpoint->enabled) {
            return new ManualCheckOutcome(
                status: ManualCheckOutcome::STATUS_PAUSED,
                runId: null,
                message: 'This endpoint is paused. Enable it before requesting a check.',
            );
        }

        $userLimit = max(1, (int) config('certwatch.manual_rate.per_user_per_minute', 6));
        $endpointLimit = max(1, (int) config('certwatch.manual_rate.per_endpoint_per_minute', 2));

        $userKey = 'certwatch:manual-check:user:'.$actor->id;
        $endpointKey = 'certwatch:manual-check:endpoint:'.$endpoint->id;

        if (RateLimiter::tooManyAttempts($userKey, $userLimit) || RateLimiter::tooManyAttempts($endpointKey, $endpointLimit)) {
            $wait = max(
                RateLimiter::availableIn($userKey),
                RateLimiter::availableIn($endpointKey),
                1,
            );

            return new ManualCheckOutcome(
                status: ManualCheckOutcome::STATUS_RATE_LIMITED,
                runId: null,
                retryAfterSeconds: $wait,
                message: sprintf('Too many manual checks. Try again in %d second%s.', $wait, $wait === 1 ? '' : 's'),
            );
        }

        // Only consume quota when the request is not already satisfied by an active run.
        $active = $endpoint->checkRuns()
            ->whereIn('state', ['queued', 'running'])
            ->first();

        if ($active !== null) {
            return new ManualCheckOutcome(
                status: ManualCheckOutcome::STATUS_ALREADY_ACTIVE,
                runId: $active->id,
                message: $active->state->value === 'running'
                    ? 'A check is already running for this endpoint. Its result will appear when it completes.'
                    : 'A check is already queued for this endpoint. Its result will appear when it completes.',
            );
        }

        RateLimiter::hit($userKey, 60);
        RateLimiter::hit($endpointKey, 60);

        $result = $this->lifecycle->requestManual($endpoint, $actor, $this->clock->now());

        if ($result['run'] === null) {
            return new ManualCheckOutcome(
                status: ManualCheckOutcome::STATUS_PAUSED,
                runId: null,
                message: 'The endpoint is no longer available.',
            );
        }

        if (! $result['created']) {
            return new ManualCheckOutcome(
                status: ManualCheckOutcome::STATUS_ALREADY_ACTIVE,
                runId: $result['run']->id,
                message: 'A check is already in progress for this endpoint.',
            );
        }

        return new ManualCheckOutcome(
            status: ManualCheckOutcome::STATUS_QUEUED,
            runId: $result['run']->id,
            message: 'Check queued. The result will appear once a worker completes it.',
        );
    }
}
