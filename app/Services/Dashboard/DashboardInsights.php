<?php

namespace App\Services\Dashboard;

use App\Contracts\Clock;
use App\Enums\NetworkOutcome;
use App\Enums\ObservationOutcome;
use App\Enums\VerificationOutcome;
use App\Models\CheckResult;
use App\Models\User;
use App\Services\Endpoints\EndpointView;
use Illuminate\Support\Collection;

/**
 * Read-only analytics for the dashboard: certificate expiry horizon, recent
 * check reliability, upcoming expirations and recent leaf-certificate changes.
 *
 * All data is derived from the same EndpointView collection used by the
 * endpoint list so statuses and counts can never drift apart.
 */
class DashboardInsights
{
    public function __construct(private readonly Clock $clock) {}

    /**
     * @param  Collection<int, EndpointView>  $views
     * @param  array<string, int>  $summary
     * @return array<string, mixed>
     */
    public function build(User $user, Collection $views, array $summary): array
    {
        $now = $this->clock->now();

        $buckets = [
            'expired' => ['key' => 'expired', 'label' => 'Expired', 'tone' => 'danger', 'count' => 0],
            'within_7' => ['key' => 'within_7', 'label' => 'Within 7 days', 'tone' => 'danger', 'count' => 0],
            'within_30' => ['key' => 'within_30', 'label' => '8–30 days', 'tone' => 'warn', 'count' => 0],
            'within_90' => ['key' => 'within_90', 'label' => '31–90 days', 'tone' => 'brand', 'count' => 0],
            'later' => ['key' => 'later', 'label' => 'More than 90 days', 'tone' => 'ok', 'count' => 0],
            'unknown' => ['key' => 'unknown', 'label' => 'Unknown', 'tone' => 'muted', 'count' => 0],
        ];

        foreach ($views as $view) {
            $remaining = $view->report->remainingSeconds;

            if ($remaining === null) {
                $buckets['unknown']['count']++;

                continue;
            }

            if ($remaining <= 0) {
                $buckets['expired']['count']++;
            } elseif ($remaining <= 7 * 86400) {
                $buckets['within_7']['count']++;
            } elseif ($remaining <= 30 * 86400) {
                $buckets['within_30']['count']++;
            } elseif ($remaining <= 90 * 86400) {
                $buckets['within_90']['count']++;
            } else {
                $buckets['later']['count']++;
            }
        }

        $total = max(0, (int) ($summary['total'] ?? $views->count()));

        foreach ($buckets as $key => $bucket) {
            $buckets[$key]['percent'] = $total > 0 ? round(($bucket['count'] / $total) * 100, 1) : 0.0;
        }

        $upcoming = $views
            ->filter(static function (EndpointView $view): bool {
                $remaining = $view->report->remainingSeconds;

                return $view->endpoint->enabled
                    && ! $view->report->stale
                    && $remaining !== null
                    && $remaining > 0
                    && $view->report->status->isVerifiedHealthy();
            })
            ->sortBy(static fn (EndpointView $view): int => $view->report->remainingSeconds ?? PHP_INT_MAX)
            ->take(5)
            ->values();

        $enabled = $views->filter(static fn (EndpointView $view): bool => $view->endpoint->enabled)->count();
        $verifiedOk = (int) ($summary['verified_ok'] ?? 0);
        $coveragePercent = $total > 0 ? (int) round(($verifiedOk / $total) * 100) : 0;

        $since24h = $now->subDay();
        $since30d = $now->subDays(30);

        $checksTotal24h = CheckResult::query()
            ->whereIn('endpoint_id', $user->endpoints()->select('id'))
            ->where('observed_at', '>=', $since24h)
            ->count();

        $checksVerified24h = CheckResult::query()
            ->whereIn('endpoint_id', $user->endpoints()->select('id'))
            ->where('observed_at', '>=', $since24h)
            ->where('network_outcome', NetworkOutcome::Ok->value)
            ->where('observation_outcome', ObservationOutcome::Captured->value)
            ->where('verification_outcome', VerificationOutcome::Verified->value)
            ->count();

        $checkSuccessRate = $checksTotal24h > 0
            ? (int) round(($checksVerified24h / $checksTotal24h) * 100)
            : null;

        $changesCount30d = CheckResult::query()
            ->whereIn('endpoint_id', $user->endpoints()->select('id'))
            ->where('certificate_changed', true)
            ->where('observed_at', '>=', $since30d)
            ->count();

        $recentChanges = CheckResult::query()
            ->whereIn('endpoint_id', $user->endpoints()->select('id'))
            ->where('certificate_changed', true)
            ->where('observed_at', '>=', $since30d)
            ->with('endpoint')
            ->orderByDesc('observed_at')
            ->orderByDesc('id')
            ->limit(5)
            ->get();

        return [
            'expiryBuckets' => array_values($buckets),
            'upcoming' => $upcoming,
            'coverage' => [
                'enabled' => $enabled,
                'verified_ok' => $verifiedOk,
                'percent' => $coveragePercent,
            ],
            'checks24h' => [
                'total' => $checksTotal24h,
                'verified' => $checksVerified24h,
                'failed' => $checksTotal24h - $checksVerified24h,
                'success_rate' => $checkSuccessRate,
            ],
            'changes' => [
                'count_30d' => $changesCount30d,
                'items' => $recentChanges,
            ],
        ];
    }
}
