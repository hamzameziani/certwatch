<?php

namespace Tests\Unit;

use App\Enums\EndpointStatus;
use App\Enums\NetworkOutcome;
use App\Enums\ObservationOutcome;
use App\Enums\VerificationOutcome;
use App\Models\CheckResult;
use App\Models\Endpoint;
use App\Services\Status\StatusEngine;
use App\Support\FrozenClock;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class StatusEngineTest extends TestCase
{
    private CarbonImmutable $now;

    private FrozenClock $clock;

    private StatusEngine $engine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = CarbonImmutable::parse('2026-06-15 12:00:00', 'UTC');
        $this->clock = new FrozenClock($this->now);
        $this->engine = new StatusEngine($this->clock);
    }

    private function endpoint(bool $enabled = true, int $interval = 60): Endpoint
    {
        return new Endpoint([
            'enabled' => $enabled,
            'check_interval_minutes' => $interval,
            'hostname' => 'example.com',
            'port' => 443,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeResult(array $overrides = []): CheckResult
    {
        return new CheckResult(array_merge([
            'observed_at' => $this->now->subMinutes(5),
            'network_outcome' => NetworkOutcome::Ok,
            'observation_outcome' => ObservationOutcome::Captured,
            'verification_outcome' => VerificationOutcome::Verified,
            'valid_from' => $this->now->subDays(10),
            'valid_until' => $this->now->addDays(60),
            'leaf_fingerprint_sha256' => str_repeat('a', 64),
        ], $overrides));
    }

    public function test_paused_takes_precedence_over_everything(): void
    {
        $report = $this->engine->evaluate($this->endpoint(enabled: false), $this->makeResult(['valid_until' => $this->now->subDay()]), [30, 14, 7, 1], $this->now);

        $this->assertSame(EndpointStatus::Paused, $report->status);
    }

    public function test_pending_when_no_result(): void
    {
        $report = $this->engine->evaluate($this->endpoint(), null, [30, 14, 7, 1], $this->now);

        $this->assertSame(EndpointStatus::Pending, $report->status);
        $this->assertFalse($report->stale);
        $this->assertNull($report->remainingSeconds);
    }

    public function test_check_failed_precedes_expired(): void
    {
        $report = $this->engine->evaluate($this->endpoint(), $this->makeResult([
            'network_outcome' => NetworkOutcome::DnsFailed,
            'observation_outcome' => ObservationOutcome::NotAttempted,
            'verification_outcome' => VerificationOutcome::NotAttempted,
            'valid_from' => null,
            'valid_until' => null,
        ]), [30, 14, 7, 1], $this->now);

        $this->assertSame(EndpointStatus::CheckFailed, $report->status);
    }

    public function test_inconsistent_handshakes_are_check_failed_even_with_future_expiry(): void
    {
        $report = $this->engine->evaluate($this->endpoint(), $this->makeResult([
            'observation_outcome' => ObservationOutcome::Inconsistent,
            'verification_outcome' => VerificationOutcome::Indeterminate,
            'valid_until' => $this->now->addDays(90),
        ]), [30, 14, 7, 1], $this->now);

        $this->assertSame(EndpointStatus::CheckFailed, $report->status);
    }

    public function test_observation_failed_is_check_failed(): void
    {
        $report = $this->engine->evaluate($this->endpoint(), $this->makeResult([
            'observation_outcome' => ObservationOutcome::Failed,
            'verification_outcome' => VerificationOutcome::Indeterminate,
        ]), [30, 14, 7, 1], $this->now);

        $this->assertSame(EndpointStatus::CheckFailed, $report->status);
    }

    public function test_incoherent_dates_are_check_failed(): void
    {
        $report = $this->engine->evaluate($this->endpoint(), $this->makeResult([
            'valid_from' => $this->now->addDays(5),
            'valid_until' => $this->now->subDays(5),
        ]), [30, 14, 7, 1], $this->now);

        $this->assertSame(EndpointStatus::CheckFailed, $report->status);
        $this->assertNull($report->remainingSeconds);
    }

    public function test_network_ok_but_missing_dates_is_check_failed(): void
    {
        $report = $this->engine->evaluate($this->endpoint(), $this->makeResult([
            'valid_until' => null,
        ]), [30, 14, 7, 1], $this->now);

        $this->assertSame(EndpointStatus::CheckFailed, $report->status);
    }

    public function test_expired_is_decided_before_verification_failure(): void
    {
        $report = $this->engine->evaluate($this->endpoint(), $this->makeResult([
            'verification_outcome' => VerificationOutcome::Failed,
            'valid_from' => $this->now->subDays(90),
            'valid_until' => $this->now->subSecond(),
        ]), [30, 14, 7, 1], $this->now);

        $this->assertSame(EndpointStatus::Expired, $report->status);
        $this->assertSame(-1, $report->remainingSeconds);
    }

    public function test_expiry_boundary_is_inclusive_at_now(): void
    {
        $report = $this->engine->evaluate($this->endpoint(), $this->makeResult([
            'valid_until' => $this->now,
        ]), [30, 14, 7, 1], $this->now);

        $this->assertSame(EndpointStatus::Expired, $report->status);
    }

    public function test_not_yet_valid_precedes_invalid(): void
    {
        $report = $this->engine->evaluate($this->endpoint(), $this->makeResult([
            'verification_outcome' => VerificationOutcome::Failed,
            'valid_from' => $this->now->addSecond(),
            'valid_until' => $this->now->addDays(60),
        ]), [30, 14, 7, 1], $this->now);

        $this->assertSame(EndpointStatus::NotYetValid, $report->status);
    }

    public function test_valid_from_equal_to_now_is_valid(): void
    {
        $report = $this->engine->evaluate($this->endpoint(), $this->makeResult([
            'valid_from' => $this->now,
        ]), [30, 14, 7, 1], $this->now);

        $this->assertSame(EndpointStatus::Healthy, $report->status);
    }

    public function test_invalid_when_dates_valid_but_verification_failed(): void
    {
        $report = $this->engine->evaluate($this->endpoint(), $this->makeResult([
            'verification_outcome' => VerificationOutcome::Failed,
        ]), [30, 14, 7, 1], $this->now);

        $this->assertSame(EndpointStatus::Invalid, $report->status);
    }

    public function test_indeterminate_verification_is_check_failed(): void
    {
        $report = $this->engine->evaluate($this->endpoint(), $this->makeResult([
            'verification_outcome' => VerificationOutcome::Indeterminate,
        ]), [30, 14, 7, 1], $this->now);

        $this->assertSame(EndpointStatus::CheckFailed, $report->status);
    }

    public function test_expiring_boundary_is_exactly_the_largest_threshold(): void
    {
        $exactly = $this->engine->evaluate(
            $this->endpoint(),
            $this->makeResult(['valid_until' => $this->now->addDays(30)]),
            [30, 14, 7, 1],
            $this->now,
        );

        $this->assertSame(EndpointStatus::Expiring, $exactly->status);
        $this->assertSame(30, $exactly->remainingDays);

        $oneSecondMore = $this->engine->evaluate(
            $this->endpoint(),
            $this->makeResult(['valid_until' => $this->now->addDays(30)->addSecond()]),
            [30, 14, 7, 1],
            $this->now,
        );

        $this->assertSame(EndpointStatus::Healthy, $oneSecondMore->status);
        $this->assertSame(31, $oneSecondMore->remainingDays);
    }

    public function test_expiring_uses_smallest_configured_threshold_if_only_one(): void
    {
        $report = $this->engine->evaluate(
            $this->endpoint(),
            $this->makeResult(['valid_until' => $this->now->addDays(8)]),
            [7],
            $this->now,
        );

        $this->assertSame(EndpointStatus::Healthy, $report->status);
    }

    public function test_healthy_when_verified_outside_thresholds(): void
    {
        $report = $this->engine->evaluate($this->endpoint(), $this->makeResult(), [30, 14, 7, 1], $this->now);

        $this->assertSame(EndpointStatus::Healthy, $report->status);
        $this->assertFalse($report->stale);
        $this->assertSame(60 * 86400, $report->remainingSeconds);
    }

    public function test_stale_after_max_of_two_intervals_and_two_hours(): void
    {
        // 60-minute interval => 2 x 60min = 2h; staleAfter = 2h.
        $endpoint = $this->endpoint(interval: 60);
        $this->assertSame(7200, $endpoint->staleAfterSeconds());

        $atBoundary = $this->engine->evaluate($endpoint, $this->makeResult(['observed_at' => $this->now->subSeconds(7200)]), [30], $this->now);
        $this->assertFalse($atBoundary->stale, 'Exactly at the stale boundary is not stale yet.');
        $this->assertSame(EndpointStatus::Healthy, $atBoundary->status);

        $pastBoundary = $this->engine->evaluate($endpoint, $this->makeResult(['observed_at' => $this->now->subSeconds(7201)]), [30], $this->now);
        $this->assertTrue($pastBoundary->stale);
        // Status itself is unchanged; staleness is a separate signal.
        $this->assertSame(EndpointStatus::Healthy, $pastBoundary->status);
        $this->assertStringContainsString('stale', $pastBoundary->explanation);
    }

    public function test_stale_window_scales_with_interval_above_two_hours(): void
    {
        // 6-hour interval => 2 x 6h = 12h.
        $endpoint = $this->endpoint(interval: 360);
        $this->assertSame(43200, $endpoint->staleAfterSeconds());

        $fresh = $this->engine->evaluate($endpoint, $this->makeResult(['observed_at' => $this->now->subHours(11)]), [30], $this->now);
        $this->assertFalse($fresh->stale);

        $stale = $this->engine->evaluate($endpoint, $this->makeResult(['observed_at' => $this->now->subHours(13)]), [30], $this->now);
        $this->assertTrue($stale->stale);
    }

    public function test_stale_does_not_change_paused_status(): void
    {
        $report = $this->engine->evaluate(
            $this->endpoint(enabled: false),
            $this->makeResult(['observed_at' => $this->now->subDays(30)]),
            [30],
            $this->now,
        );

        $this->assertSame(EndpointStatus::Paused, $report->status);
        $this->assertTrue($report->stale);
    }

    public function test_remaining_days_rounds_up_and_floors_at_zero(): void
    {
        $this->assertSame('Unknown', $this->engine->formatRemainingDays(null));
        $this->assertSame('0 days', $this->engine->formatRemainingDays(0));
        $this->assertSame('0 days', $this->engine->formatRemainingDays(-500));
        $this->assertSame('1 day', $this->engine->formatRemainingDays(1));
        $this->assertSame('1 day', $this->engine->formatRemainingDays(86400));
        $this->assertSame('2 days', $this->engine->formatRemainingDays(86401));
        $this->assertSame('30 days', $this->engine->formatRemainingDays(30 * 86400));
    }

    public function test_thresholds_are_normalized_positive_unique_ascending(): void
    {
        $this->assertSame([1, 7, 14, 30], $this->engine->normalizeThresholds([30, 0, -3, 14, 7, 1, 14, 'abc']));
        $this->assertSame([], $this->engine->normalizeThresholds([0, -1, 'x']));
    }
}
