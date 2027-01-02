<?php

use App\Models\Endpoint;
use App\Services\Checks\ManualCheckOutcome;
use App\Services\Checks\ManualCheckService;
use App\Services\Endpoints\EndpointListing;
use App\Services\Endpoints\EndpointService;
use App\Services\Status\StatusEngine;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

new #[Title('Endpoints')] class extends Component
{
    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(except: 'all')]
    public string $status = 'all';

    #[Url(except: '')]
    public string $tag = '';

    #[Url(except: 'status')]
    public string $sort = 'status';

    #[Url(except: 1)]
    public int $page = 1;

    /** @var array<int, int|string> */
    public array $selected = [];

    public ?string $feedbackTone = null;

    public ?string $feedbackMessage = null;

    public function updatedSearch(): void
    {
        $this->resetListingState();
    }

    public function updatedStatus(): void
    {
        $this->resetListingState();
    }

    public function updatedTag(): void
    {
        $this->resetListingState();
    }

    public function updatedSort(): void
    {
        $this->resetListingState();
    }

    public function updatedPage(): void
    {
        $this->selected = [];
    }

    public function filterByTag(string $tag): void
    {
        $normalized = mb_strtolower(trim($tag));

        $this->tag = $this->tag === $normalized ? '' : $normalized;
        $this->resetListingState();
    }

    public function clearFilters(): void
    {
        $this->search = '';
        $this->status = 'all';
        $this->tag = '';
        $this->sort = 'status';
        $this->resetListingState();
    }

    public function clearSelection(): void
    {
        $this->selected = [];
    }

    public function togglePageSelection(): void
    {
        $pageIds = $this->pageEndpointIds();
        $selectedIds = $this->selectedIds();
        $allSelected = $pageIds !== [] && array_diff($pageIds, $selectedIds) === [];

        if ($allSelected) {
            $this->selected = array_values(array_diff($selectedIds, $pageIds));

            return;
        }

        $this->selected = array_values(array_unique(array_merge($selectedIds, $pageIds)));
    }

    public function checkNow(int $endpointId, ManualCheckService $manual): void
    {
        /** @var Endpoint $endpoint */
        $endpoint = auth()->user()->endpoints()->findOrFail($endpointId);
        Gate::authorize('check', $endpoint);

        $outcome = $manual->request($endpoint, auth()->user());

        $this->feedbackTone = match ($outcome->status) {
            ManualCheckOutcome::STATUS_QUEUED => 'success',
            ManualCheckOutcome::STATUS_ALREADY_ACTIVE => 'info',
            default => 'warn',
        };
        $this->feedbackMessage = $outcome->message;
    }

    public function bulkPause(EndpointService $service): void
    {
        $ids = $this->selectedIds();

        if ($ids === []) {
            return;
        }

        $updated = $service->setEnabledForUser(auth()->user(), $ids, false);
        $this->selected = [];

        if ($updated === 0) {
            $this->feedbackTone = 'info';
            $this->feedbackMessage = 'The selected endpoints were already paused.';

            return;
        }

        $this->feedbackTone = 'success';
        $this->feedbackMessage = sprintf(
            '%d endpoint%s paused. Scheduled checks and alerts stop for them.',
            $updated,
            $updated === 1 ? '' : 's',
        );
    }

    public function bulkResume(EndpointService $service): void
    {
        $ids = $this->selectedIds();

        if ($ids === []) {
            return;
        }

        $updated = $service->setEnabledForUser(auth()->user(), $ids, true);
        $this->selected = [];

        if ($updated === 0) {
            $this->feedbackTone = 'info';
            $this->feedbackMessage = 'The selected endpoints were already enabled.';

            return;
        }

        $this->feedbackTone = 'success';
        $this->feedbackMessage = sprintf(
            '%d endpoint%s enabled. A check is scheduled promptly for each.',
            $updated,
            $updated === 1 ? '' : 's',
        );
    }

    public function bulkCheck(ManualCheckService $manual): void
    {
        $ids = $this->selectedIds();

        if ($ids === []) {
            return;
        }

        $endpoints = auth()->user()->endpoints()->whereIn('id', $ids)->orderBy('id')->get();
        $queued = 0;
        $active = 0;
        $limited = 0;
        $paused = 0;

        foreach ($endpoints as $endpoint) {
            Gate::authorize('check', $endpoint);

            if (! $endpoint->enabled) {
                $paused++;

                continue;
            }

            $outcome = $manual->request($endpoint, auth()->user());

            match ($outcome->status) {
                ManualCheckOutcome::STATUS_QUEUED => $queued++,
                ManualCheckOutcome::STATUS_ALREADY_ACTIVE => $active++,
                default => $limited++,
            };
        }

        $this->selected = [];

        $parts = [];

        if ($queued > 0) {
            $parts[] = sprintf('%d check%s queued', $queued, $queued === 1 ? '' : 's');
        }

        if ($active > 0) {
            $parts[] = sprintf('%d already in progress', $active);
        }

        if ($limited > 0) {
            $parts[] = sprintf('%d rate-limited', $limited);
        }

        if ($paused > 0) {
            $parts[] = sprintf('%d paused and skipped', $paused);
        }

        if ($parts === []) {
            $this->feedbackTone = 'warn';
            $this->feedbackMessage = 'No endpoints were found for this selection.';

            return;
        }

        $this->feedbackTone = $queued > 0 ? 'success' : ($limited > 0 ? 'warn' : 'info');
        $this->feedbackMessage = 'Selected checks: '.implode(', ', $parts).'.'
            .($queued > 0 ? ' Results appear once a worker completes each check.' : '');
    }

    public function bulkDelete(EndpointService $service): void
    {
        $ids = $this->selectedIds();

        if ($ids === []) {
            return;
        }

        $deleted = $service->deleteManyForUser(auth()->user(), $ids);
        $this->selected = [];
        $this->page = 1;

        if ($deleted === 0) {
            $this->feedbackTone = 'warn';
            $this->feedbackMessage = 'No matching endpoints were found for this selection.';

            return;
        }

        $this->feedbackTone = 'success';
        $this->feedbackMessage = sprintf(
            '%d endpoint%s deleted along with check history, alert delivery history and incident state.',
            $deleted,
            $deleted === 1 ? '' : 's',
        );
    }

    public function with(): array
    {
        $user = auth()->user();
        $listing = app(EndpointListing::class);

        $paginator = $listing->paginate($user, $this->currentFilters(), 12, null, $this->page);

        $pageIds = [];

        foreach ($paginator->items() as $view) {
            $pageIds[] = $view->endpoint->id;
        }

        $selectedIds = $this->selectedIds();
        $selectedOnPage = array_values(array_intersect($selectedIds, $pageIds));

        $exportQuery = array_filter([
            'q' => trim($this->search),
            'status' => $this->status !== 'all' ? $this->status : null,
            'tag' => $this->tag !== '' ? $this->tag : null,
            'sort' => $this->sort !== 'status' ? $this->sort : null,
        ], static fn ($value): bool => $value !== null && $value !== '');

        return [
            'views' => $paginator->items(),
            'paginator' => $paginator,
            'totalEndpoints' => $user->endpoints()->count(),
            'hasFilters' => trim($this->search) !== '' || $this->status !== 'all' || $this->sort !== 'status' || $this->tag !== '',
            'tagCounts' => $listing->tagCounts($listing->views($user)),
            'activeTag' => mb_strtolower(trim($this->tag)),
            'selectedCount' => count($selectedIds),
            'selectedIds' => $selectedIds,
            'allPageSelected' => $pageIds !== [] && count($selectedOnPage) === count($pageIds),
            'exportUrl' => route('endpoints.export', $exportQuery),
            'statusEngine' => app(StatusEngine::class),
            'statusFilters' => [
                'all' => 'All statuses',
                'attention' => 'Needs attention (problems or stale)',
                'healthy' => 'Healthy',
                'expiring' => 'Expiring soon',
                'invalid' => 'Verification failed',
                'expired' => 'Expired',
                'not_yet_valid' => 'Not yet valid',
                'check_failed' => 'Check failed',
                'stale' => 'Stale result',
                'pending' => 'Pending first check',
                'paused' => 'Paused',
            ],
            'sortOptions' => [
                'status' => 'Most urgent first',
                'name' => 'Name (A-Z)',
                'expires' => 'Expiring soonest',
                'checked' => 'Recently checked',
                'created' => 'Newest added',
            ],
        ];
    }

    /**
     * @return array{search: string, status: string, tag: string, sort: string}
     */
    private function currentFilters(): array
    {
        return [
            'search' => $this->search,
            'status' => $this->status,
            'tag' => $this->tag,
            'sort' => $this->sort,
        ];
    }

    private function resetListingState(): void
    {
        $this->page = 1;
        $this->selected = [];
    }

    /**
     * @return array<int, int>
     */
    private function selectedIds(): array
    {
        $ids = [];

        foreach ($this->selected as $id) {
            if (is_int($id) || (is_string($id) && ctype_digit($id))) {
                $value = (int) $id;

                if ($value > 0) {
                    $ids[] = $value;
                }
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * @return array<int, int>
     */
    private function pageEndpointIds(): array
    {
        $paginator = app(EndpointListing::class)->paginate(
            auth()->user(),
            $this->currentFilters(),
            12,
            null,
            $this->page,
        );

        $ids = [];

        foreach ($paginator->items() as $view) {
            $ids[] = $view->endpoint->id;
        }

        return $ids;
    }
};
?>

<div>
    <x-ui.page-header
        title="Endpoints"
        description="Public hostnames and ports you monitor. Status reflects the latest completed check; freshness is shown separately."
        eyebrow="Monitoring"
    >
        <x-slot:actions>
            <a href="{{ $exportUrl }}" class="inline-flex h-9 items-center gap-2 rounded-lg border border-line bg-surface/70 px-3.5 text-sm font-medium text-ink-soft transition-colors hover:border-brand-line hover:text-ink">
                <x-ui.icon name="download" class="h-4 w-4" />
                Export CSV
            </a>
            <x-ui.button :href="route('endpoints.create')" wire:navigate>
                <x-ui.icon name="plus" class="h-4 w-4" />
                Add endpoint
            </x-ui.button>
        </x-slot:actions>
    </x-ui.page-header>

    @if (session('status') || $feedbackMessage)
        <div aria-live="polite" class="mb-4 space-y-3">
            @if (session('status'))
                <x-ui.alert tone="success">{{ session('status') }}</x-ui.alert>
            @endif
            @if ($feedbackMessage)
                <x-ui.alert :tone="$feedbackTone ?? 'info'">{{ $feedbackMessage }}</x-ui.alert>
            @endif
        </div>
    @endif

    @if ($totalEndpoints === 0)
        <x-ui.empty-state
            title="No endpoints yet"
            description="Add a public hostname on port {{ implode(' or ', config('certwatch.allowed_ports')) }}. The first check runs after the scheduler reserves it and a queue worker completes it."
            icon="shield"
        >
            <x-ui.button :href="route('endpoints.create')" wire:navigate>
                <x-ui.icon name="plus" class="h-4 w-4" />
                Add your first endpoint
            </x-ui.button>
        </x-ui.empty-state>
    @else
        <x-ui.card padding="p-4" class="mt-4">
            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-[1.4fr_1fr_1fr_auto] lg:items-end">
                <x-ui.input
                    id="filters-search"
                    name="filters-search"
                    label="Search"
                    type="search"
                    placeholder="Label, hostname, tag or port"
                    wire:model.live.debounce.300ms="search"
                    autocomplete="off"
                />

                <x-ui.select
                    id="filters-status"
                    name="filters-status"
                    label="Status"
                    :options="$statusFilters"
                    wire:model.live="status"
                />

                <x-ui.select
                    id="filters-sort"
                    name="filters-sort"
                    label="Sort by"
                    :options="$sortOptions"
                    wire:model.live="sort"
                />

                <div class="flex items-center gap-2 lg:pb-0.5">
                    @if ($hasFilters)
                        <x-ui.button variant="secondary" wire:click="clearFilters">Clear</x-ui.button>
                    @endif
                    <span wire:loading wire:target="search,status,tag,sort,clearFilters" class="text-xs text-ink-muted" role="status">Updating&hellip;</span>
                </div>
            </div>

            @if (count($tagCounts) > 0)
                <div class="mt-3.5 flex flex-wrap items-center gap-1.5 border-t border-line pt-3.5">
                    <span class="cw-kicker mr-1">Tags</span>
                    @foreach ($tagCounts as $tagName => $tagCount)
                        @php $isActiveTag = $activeTag === $tagName; @endphp
                        <button
                            type="button"
                            wire:click="filterByTag('{{ $tagName }}')"
                            aria-pressed="{{ $isActiveTag ? 'true' : 'false' }}"
                            class="inline-flex items-center gap-1.5 rounded-full border px-2.5 py-1 text-xs font-medium transition-colors {{ $isActiveTag ? 'border-brand-line bg-brand-soft text-brand-strong' : 'border-line bg-surface/70 text-ink-soft hover:border-brand-line/60 hover:text-ink' }}"
                        >
                            {{ $tagName }}
                            <span class="font-mono text-[0.65rem] tabular-nums {{ $isActiveTag ? 'text-brand-strong/80' : 'text-ink-muted' }}">{{ $tagCount }}</span>
                        </button>
                    @endforeach
                    @if ($activeTag !== '')
                        <button type="button" wire:click="filterByTag('{{ $activeTag }}')" class="ml-1 text-xs font-medium text-ink-muted underline decoration-line-strong underline-offset-2 hover:text-ink">Clear tag</button>
                    @endif
                </div>
            @endif
        </x-ui.card>

        @if (count($views) === 0)
            <div class="mt-4">
                <x-ui.empty-state
                    title="No endpoints match these filters"
                    description="Try a different search term, status or tag filter. Your endpoints are still being monitored."
                    icon="search"
                >
                    <x-ui.button variant="secondary" wire:click="clearFilters">Clear filters</x-ui.button>
                </x-ui.empty-state>
            </div>
        @else
            @if ($selectedCount > 0)
                <div class="mt-4 flex flex-col gap-3 rounded-xl border border-brand-line/70 bg-brand-soft/50 px-4 py-3 sm:flex-row sm:items-center sm:justify-between" role="region" aria-label="Bulk actions">
                    <p class="text-sm font-medium text-ink" aria-live="polite">{{ $selectedCount }} selected</p>
                    <div class="flex flex-wrap items-center gap-2">
                        <x-ui.button size="sm" variant="secondary" wire:click="bulkCheck" wire:loading.attr="disabled" wire:target="bulkCheck">
                            <x-ui.icon name="refresh" class="h-3.5 w-3.5" />
                            <span wire:loading.remove wire:target="bulkCheck">Check selected</span>
                            <span wire:loading wire:target="bulkCheck">Requesting&hellip;</span>
                        </x-ui.button>
                        <x-ui.button size="sm" variant="secondary" wire:click="bulkPause" wire:loading.attr="disabled" wire:target="bulkPause">
                            <x-ui.icon name="pause" class="h-3.5 w-3.5" />
                            Pause
                        </x-ui.button>
                        <x-ui.button size="sm" variant="secondary" wire:click="bulkResume" wire:loading.attr="disabled" wire:target="bulkResume">
                            <x-ui.icon name="play" class="h-3.5 w-3.5" />
                            Resume
                        </x-ui.button>
                        <x-ui.button
                            size="sm"
                            variant="danger-ghost"
                            wire:click="bulkDelete"
                            wire:confirm="Delete {{ $selectedCount }} selected endpoint(s) and all of their history? This cannot be undone."
                            wire:loading.attr="disabled"
                            wire:target="bulkDelete"
                        >
                            <x-ui.icon name="trash" class="h-3.5 w-3.5" />
                            Delete
                        </x-ui.button>
                        <x-ui.button size="sm" variant="ghost" wire:click="clearSelection">Clear</x-ui.button>
                    </div>
                </div>
            @endif

            {{-- Desktop table --}}
            <x-ui.card padding="p-0" class="mt-4 hidden md:block">
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-line">
                        <caption class="sr-only">Monitored endpoints with current status, expiry and actions</caption>
                        <thead class="bg-subtle/50">
                            <tr>
                                <th scope="col" class="cw-table-th w-10">
                                    <input
                                        type="checkbox"
                                        @checked($allPageSelected)
                                        wire:click="togglePageSelection"
                                        aria-label="Select all endpoints on this page"
                                        class="h-4 w-4 rounded border-line-strong bg-void text-brand accent-[#2dd4bf] focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand"
                                    />
                                </th>
                                <th scope="col" class="cw-table-th">Endpoint</th>
                                <th scope="col" class="cw-table-th">Status</th>
                                <th scope="col" class="cw-table-th">Expires</th>
                                <th scope="col" class="cw-table-th">Last checked</th>
                                <th scope="col" class="cw-table-th">Every</th>
                                <th scope="col" class="cw-table-th text-right">Actions</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-line bg-surface">
                            @foreach ($views as $view)
                                @php
                                    $endpoint = $view->endpoint;
                                    $report = $view->report;
                                    $isSelected = in_array($endpoint->id, $selectedIds, true);
                                @endphp
                                <tr wire:key="endpoint-row-{{ $endpoint->id }}" class="{{ $isSelected ? 'bg-brand-soft/30' : 'hover:bg-subtle/30' }}">
                                    <td class="cw-table-td">
                                        <input
                                            type="checkbox"
                                            value="{{ $endpoint->id }}"
                                            wire:model.live="selected"
                                            aria-label="Select {{ $view->name() }}"
                                            class="h-4 w-4 rounded border-line-strong bg-void text-brand accent-[#2dd4bf] focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-brand"
                                        />
                                    </td>
                                    <td class="cw-table-td">
                                        <a href="{{ route('endpoints.show', $endpoint) }}" wire:navigate class="font-semibold text-ink hover:text-brand-strong">{{ $view->name() }}</a>
                                        <p class="cw-mono mt-0.5 text-xs text-ink-muted">{{ $endpoint->target() }}</p>
                                        @if (count($endpoint->normalizedTags()) > 0)
                                            <div class="mt-1.5 flex flex-wrap gap-1">
                                                @foreach ($endpoint->normalizedTags() as $endpointTag)
                                                    <span class="rounded border border-line bg-subtle/70 px-1.5 py-0.5 font-mono text-[0.625rem] text-ink-muted">{{ $endpointTag }}</span>
                                                @endforeach
                                            </div>
                                        @endif
                                    </td>
                                    <td class="cw-table-td">
                                        <div class="flex flex-wrap items-center gap-1.5">
                                            <x-ui.status-badge :status="$report->status" :stale="$report->stale" />
                                        </div>
                                    </td>
                                    <td class="cw-table-td">
                                        @if ($report->remainingDays !== null)
                                            <span class="font-medium text-ink">{{ $statusEngine->formatRemainingDays($report->remainingSeconds) }}</span>
                                            @if ($endpoint->latestCheck?->valid_until)
                                                <p class="mt-0.5 text-xs text-ink-muted">until <x-ui.time :value="$endpoint->latestCheck->valid_until" format="Y-m-d" /></p>
                                            @endif
                                        @else
                                            <span class="text-ink-muted">Unknown</span>
                                        @endif
                                    </td>
                                    <td class="cw-table-td text-xs">
                                        @if ($endpoint->last_checked_at)
                                            <x-ui.time :value="$endpoint->last_checked_at" />
                                        @else
                                            <span class="text-ink-muted">Never checked</span>
                                        @endif
                                    </td>
                                    <td class="cw-table-td whitespace-nowrap text-xs">{{ $endpoint->check_interval_minutes }} min</td>
                                    <td class="cw-table-td">
                                        <div class="flex items-center justify-end gap-1.5">
                                            @if ($endpoint->enabled)
                                                <x-ui.button size="sm" variant="secondary" wire:click="checkNow({{ $endpoint->id }})" wire:loading.attr="disabled" wire:target="checkNow({{ $endpoint->id }})">
                                                    <span wire:loading.remove wire:target="checkNow({{ $endpoint->id }})">Check now</span>
                                                    <span wire:loading wire:target="checkNow({{ $endpoint->id }})">Requesting&hellip;</span>
                                                </x-ui.button>
                                            @else
                                                <a href="{{ route('endpoints.edit', $endpoint) }}" wire:navigate class="text-xs font-medium text-ink-muted underline decoration-line-strong underline-offset-2 hover:text-ink" title="This endpoint is paused. Enable it to run checks.">Paused &mdash; enable to check</a>
                                            @endif
                                            <a href="{{ route('endpoints.show', $endpoint) }}" wire:navigate class="inline-flex h-8 w-8 items-center justify-center rounded-md text-ink-muted hover:bg-subtle hover:text-ink" aria-label="View {{ $view->name() }}">
                                                <x-ui.icon name="chevron-right" class="h-4 w-4" />
                                            </a>
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                <x-ui.pagination :paginator="$paginator" label="endpoints" />
            </x-ui.card>

            {{-- Mobile cards --}}
            <div class="mt-4 space-y-3 md:hidden">
                <div class="flex items-center justify-between gap-3 px-1">
                    <label class="inline-flex items-center gap-2 text-xs font-medium text-ink-soft">
                        <input
                            type="checkbox"
                            @checked($allPageSelected)
                            wire:click="togglePageSelection"
                            class="h-4 w-4 rounded border-line-strong bg-void text-brand accent-[#2dd4bf]"
                        />
                        Select all on this page
                    </label>
                    <span class="text-xs text-ink-muted">{{ count($views) }} shown</span>
                </div>

                @foreach ($views as $view)
                    @php
                        $endpoint = $view->endpoint;
                        $report = $view->report;
                        $isSelected = in_array($endpoint->id, $selectedIds, true);
                    @endphp
                    <x-ui.card padding="p-4" wire:key="endpoint-card-{{ $endpoint->id }}" class="{{ $isSelected ? 'border-brand-line/70' : '' }}">
                        <div class="flex items-start gap-3">
                            <input
                                type="checkbox"
                                value="{{ $endpoint->id }}"
                                wire:model.live="selected"
                                aria-label="Select {{ $view->name() }}"
                                class="mt-0.5 h-4 w-4 shrink-0 rounded border-line-strong bg-void text-brand accent-[#2dd4bf]"
                            />
                            <div class="min-w-0 flex-1">
                                <div class="flex items-start justify-between gap-3">
                                    <div class="min-w-0">
                                        <a href="{{ route('endpoints.show', $endpoint) }}" wire:navigate class="block truncate text-sm font-semibold text-ink">{{ $view->name() }}</a>
                                        <p class="cw-mono mt-0.5 truncate text-xs text-ink-muted">{{ $endpoint->target() }}</p>
                                        @if (count($endpoint->normalizedTags()) > 0)
                                            <div class="mt-1.5 flex flex-wrap gap-1">
                                                @foreach ($endpoint->normalizedTags() as $endpointTag)
                                                    <span class="rounded border border-line bg-subtle/70 px-1.5 py-0.5 font-mono text-[0.625rem] text-ink-muted">{{ $endpointTag }}</span>
                                                @endforeach
                                            </div>
                                        @endif
                                    </div>
                                    <x-ui.status-badge :status="$report->status" :stale="$report->stale" class="shrink-0" />
                                </div>

                                <dl class="mt-3 grid grid-cols-2 gap-x-4 gap-y-2 text-xs">
                                    <div>
                                        <dt class="text-ink-muted">Expires</dt>
                                        <dd class="mt-0.5 font-medium text-ink">
                                            @if ($report->remainingDays !== null)
                                                {{ $statusEngine->formatRemainingDays($report->remainingSeconds) }}
                                            @else
                                                Unknown
                                            @endif
                                        </dd>
                                    </div>
                                    <div>
                                        <dt class="text-ink-muted">Last checked</dt>
                                        <dd class="mt-0.5 text-ink">
                                            @if ($endpoint->last_checked_at)
                                                <x-ui.time :value="$endpoint->last_checked_at" />
                                            @else
                                                Never
                                            @endif
                                        </dd>
                                    </div>
                                    <div>
                                        <dt class="text-ink-muted">Interval</dt>
                                        <dd class="mt-0.5 text-ink">Every {{ $endpoint->check_interval_minutes }} min</dd>
                                    </div>
                                </dl>

                                <div class="mt-4 flex items-center gap-2">
                                    @if ($endpoint->enabled)
                                        <x-ui.button size="sm" variant="secondary" wire:click="checkNow({{ $endpoint->id }})" wire:loading.attr="disabled" wire:target="checkNow({{ $endpoint->id }})">
                                            <span wire:loading.remove wire:target="checkNow({{ $endpoint->id }})">Check now</span>
                                            <span wire:loading wire:target="checkNow({{ $endpoint->id }})">Requesting&hellip;</span>
                                        </x-ui.button>
                                    @else
                                        <span class="text-xs text-ink-muted">Paused &mdash; <a href="{{ route('endpoints.edit', $endpoint) }}" wire:navigate class="cw-link">enable to check</a></span>
                                    @endif
                                    <x-ui.button size="sm" variant="ghost" :href="route('endpoints.show', $endpoint)" wire:navigate class="ml-auto">Details</x-ui.button>
                                </div>
                            </div>
                        </div>
                    </x-ui.card>
                @endforeach

                <x-ui.card padding="p-0">
                    <x-ui.pagination :paginator="$paginator" label="endpoints" />
                </x-ui.card>
            </div>
        @endif
    @endif
</div>
