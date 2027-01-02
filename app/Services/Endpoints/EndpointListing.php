<?php

namespace App\Services\Endpoints;

use App\Contracts\Clock;
use App\Enums\EndpointStatus;
use App\Models\Endpoint;
use App\Models\IncidentState;
use App\Models\User;
use App\Services\Status\StatusEngine;
use Carbon\CarbonImmutable;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Owner-scoped endpoint listing, filtering, sorting and aggregate counts.
 *
 * Status is always computed with the same StatusEngine used everywhere else so
 * counts, filters and the list can never disagree. Data is loaded with a single
 * eager-loaded query per user to avoid N+1 queries.
 */
class EndpointListing
{
    public const FILTERS = ['all', 'attention', 'healthy', 'expiring', 'invalid', 'expired', 'not_yet_valid', 'check_failed', 'pending', 'paused', 'stale'];

    public const SORTS = ['status', 'name', 'expires', 'checked', 'created'];

    public function __construct(
        private readonly StatusEngine $status,
        private readonly Clock $clock,
    ) {}

    /**
     * @return Collection<int, EndpointView>
     */
    public function views(User $user, ?CarbonImmutable $now = null): Collection
    {
        $now ??= $this->clock->now();
        $thresholds = $user->ensureAlertPreference()->expiry_threshold_days ?? config('certwatch.default_thresholds', [30, 14, 7, 1]);

        $endpoints = Endpoint::query()
            ->where('user_id', $user->id)
            ->with('latestCheck')
            ->get();

        return $endpoints->map(fn (Endpoint $endpoint): EndpointView => new EndpointView(
            endpoint: $endpoint,
            report: $this->status->evaluate($endpoint, $endpoint->latestCheck, $thresholds, $now),
        ));
    }

    /**
     * @param  array{search?: string|null, status?: string|null, sort?: string|null, direction?: string|null, tag?: string|null}  $filters
     * @return LengthAwarePaginator<int, EndpointView>
     */
    public function paginate(User $user, array $filters = [], int $perPage = 12, ?CarbonImmutable $now = null, ?int $page = null): LengthAwarePaginator
    {
        $views = $this->filter($this->views($user, $now), $filters);
        $page = max(1, $page ?? LengthAwarePaginator::resolveCurrentPage());
        $items = $views->forPage($page, $perPage)->values();

        return new LengthAwarePaginator(
            items: $items,
            total: $views->count(),
            perPage: $perPage,
            currentPage: $page,
            options: [
                'path' => LengthAwarePaginator::resolveCurrentPath(),
                'query' => array_filter([
                    'search' => $filters['search'] ?? null,
                    'status' => $filters['status'] ?? null,
                    'sort' => $filters['sort'] ?? null,
                    'direction' => $filters['direction'] ?? null,
                    'tag' => $filters['tag'] ?? null,
                ], static fn ($v): bool => $v !== null && $v !== ''),
            ],
        );
    }

    /**
     * @param  Collection<int, EndpointView>  $views
     * @param  array{search?: string|null, status?: string|null, sort?: string|null, direction?: string|null, tag?: string|null}  $filters
     * @return Collection<int, EndpointView>
     */
    public function filter(Collection $views, array $filters): Collection
    {
        $search = trim((string) ($filters['search'] ?? ''));
        $statusFilter = (string) ($filters['status'] ?? 'all');
        $tagFilter = mb_strtolower(trim((string) ($filters['tag'] ?? '')));
        $sort = (string) ($filters['sort'] ?? 'status');
        $direction = strtolower((string) ($filters['direction'] ?? 'asc')) === 'desc' ? 'desc' : 'asc';

        if (! in_array($statusFilter, self::FILTERS, true)) {
            $statusFilter = 'all';
        }

        if (! in_array($sort, self::SORTS, true)) {
            $sort = 'status';
        }

        if ($search !== '') {
            $needle = mb_strtolower($search);
            $views = $views->filter(function (EndpointView $view) use ($needle): bool {
                $endpoint = $view->endpoint;

                return Str::contains(mb_strtolower($view->name()), $needle)
                    || Str::contains(mb_strtolower($endpoint->hostname), $needle)
                    || Str::contains($endpoint->target(), $needle)
                    || Str::contains((string) $endpoint->port, $needle)
                    || collect($endpoint->normalizedTags())->contains(
                        static fn (string $tag): bool => Str::contains($tag, $needle)
                    );
            });
        }

        if ($statusFilter !== 'all') {
            $views = $views->filter(fn (EndpointView $view): bool => $this->matchesFilter($view, $statusFilter));
        }

        if ($tagFilter !== '') {
            $views = $views->filter(fn (EndpointView $view): bool => $view->endpoint->hasTag($tagFilter));
        }

        $sorted = match ($sort) {
            'name' => $views->sortBy(fn (EndpointView $v): string => mb_strtolower($v->name()).'|'.$v->endpoint->hostname.'|'.$v->endpoint->port, SORT_NATURAL)->values(),
            'expires' => $views->sort(function (EndpointView $a, EndpointView $b): int {
                $ra = $a->report->remainingSeconds;
                $rb = $b->report->remainingSeconds;

                if ($ra === null && $rb === null) {
                    return $this->tieBreak($a, $b);
                }

                if ($ra === null) {
                    return 1;
                }

                if ($rb === null) {
                    return -1;
                }

                return ($ra <=> $rb) ?: $this->tieBreak($a, $b);
            })->values(),
            'checked' => $views->sort(function (EndpointView $a, EndpointView $b): int {
                $ca = $a->endpoint->last_checked_at?->getTimestamp();
                $cb = $b->endpoint->last_checked_at?->getTimestamp();

                if ($ca === null && $cb === null) {
                    return $this->tieBreak($a, $b);
                }

                if ($ca === null) {
                    return 1;
                }

                if ($cb === null) {
                    return -1;
                }

                return ($cb <=> $ca) ?: $this->tieBreak($a, $b);
            })->values(),
            'created' => $views->sortByDesc(fn (EndpointView $v): array => [$v->endpoint->created_at?->getTimestamp() ?? 0, $v->endpoint->id])->values(),
            default => $views->sort(fn (EndpointView $a, EndpointView $b): int => $this->severityRank($a) <=> $this->severityRank($b) ?: $this->tieBreak($a, $b))->values(),
        };

        if ($direction === 'desc' && in_array($sort, ['name', 'created'], true)) {
            $sorted = $sorted->reverse()->values();
        }

        return $sorted;
    }

    /**
     * Aggregate counts that use exactly the same status rules as the list.
     *
     * @param  Collection<int, EndpointView>|null  $views
     * @return array<string, int>
     */
    public function summary(User $user, ?Collection $views = null, ?CarbonImmutable $now = null): array
    {
        $views ??= $this->views($user, $now);

        $summary = [
            'total' => $views->count(),
            'healthy' => 0,
            'expiring' => 0,
            'invalid' => 0,
            'expired' => 0,
            'not_yet_valid' => 0,
            'check_failed' => 0,
            'pending' => 0,
            'paused' => 0,
            'stale' => 0,
            'attention' => 0,
            'verified_ok' => 0,
            'open_incidents' => 0,
        ];

        foreach ($views as $view) {
            $summary[$view->report->status->value]++;

            if ($view->report->stale) {
                $summary['stale']++;
            }

            if ($view->report->status->isProblem() || $view->report->stale) {
                $summary['attention']++;
            }

            if ($view->report->status->isVerifiedHealthy() && ! $view->report->stale) {
                $summary['verified_ok']++;
            }
        }

        $summary['open_incidents'] = IncidentState::query()
            ->where('currently_open', true)
            ->whereHas('endpoint', fn ($query) => $query->where('user_id', $user->id))
            ->count();

        return $summary;
    }

    /**
     * Tag inventory across the supplied views, sorted by frequency then name.
     *
     * @param  Collection<int, EndpointView>  $views
     * @return array<string, int>
     */
    public function tagCounts(Collection $views): array
    {
        $counts = [];

        foreach ($views as $view) {
            foreach ($view->endpoint->normalizedTags() as $tag) {
                $counts[$tag] = ($counts[$tag] ?? 0) + 1;
            }
        }

        uksort($counts, static function (string $a, string $b) use ($counts): int {
            return ($counts[$b] <=> $counts[$a]) ?: strnatcasecmp($a, $b);
        });

        return $counts;
    }

    private function matchesFilter(EndpointView $view, string $filter): bool
    {
        return match ($filter) {
            'attention' => $view->report->status->isProblem() || $view->report->stale,
            'stale' => $view->report->stale,
            'healthy' => $view->report->status === EndpointStatus::Healthy,
            'expiring' => $view->report->status === EndpointStatus::Expiring,
            'invalid' => $view->report->status === EndpointStatus::Invalid,
            'expired' => $view->report->status === EndpointStatus::Expired,
            'not_yet_valid' => $view->report->status === EndpointStatus::NotYetValid,
            'check_failed' => $view->report->status === EndpointStatus::CheckFailed,
            'pending' => $view->report->status === EndpointStatus::Pending,
            'paused' => $view->report->status === EndpointStatus::Paused,
            default => true,
        };
    }

    private function severityRank(EndpointView $view): int
    {
        if ($view->report->status->isProblem()) {
            return match ($view->report->status) {
                EndpointStatus::CheckFailed => 0,
                EndpointStatus::Expired => 1,
                EndpointStatus::NotYetValid => 2,
                EndpointStatus::Invalid => 3,
                default => 4,
            };
        }

        if ($view->report->stale) {
            return 5;
        }

        return match ($view->report->status) {
            EndpointStatus::Expiring => 6,
            EndpointStatus::Pending => 7,
            EndpointStatus::Paused => 8,
            default => 9,
        };
    }

    private function tieBreak(EndpointView $a, EndpointView $b): int
    {
        return strnatcasecmp($a->name(), $b->name()) ?: ($a->endpoint->id <=> $b->endpoint->id);
    }
}
