<?php

use App\Models\Endpoint;
use App\Services\Checks\ManualCheckService;
use App\Services\Endpoints\EndpointListing;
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

    #[Url(except: 'status')]
    public string $sort = 'status';

    #[Url(except: 1)]
    public int $page = 1;

    public ?string $feedbackTone = null;

    public ?string $feedbackMessage = null;

    public function updatedSearch(): void
    {
        $this->page = 1;
    }

    public function updatedStatus(): void
    {
        $this->page = 1;
    }

    public function updatedSort(): void
    {
        $this->page = 1;
    }

    public function clearFilters(): void
    {
        $this->search = '';
        $this->status = 'all';
        $this->sort = 'status';
        $this->page = 1;
    }

    public function checkNow(int $endpointId, ManualCheckService $manual): void
    {
        /** @var Endpoint $endpoint */
        $endpoint = auth()->user()->endpoints()->findOrFail($endpointId);
        Gate::authorize('check', $endpoint);

        $outcome = $manual->request($endpoint, auth()->user());

        $this->feedbackTone = match ($outcome->status) {
            \App\Services\Checks\ManualCheckOutcome::STATUS_QUEUED => 'success',
            \App\Services\Checks\ManualCheckOutcome::STATUS_ALREADY_ACTIVE => 'info',
            default => 'warn',
        };
        $this->feedbackMessage = $outcome->message;
    }

    public function with(): array
    {
        $user = auth()->user();
        $listing = app(EndpointListing::class);

        $filters = [
            'search' => $this->search,
            'status' => $this->status,
            'sort' => $this->sort,
        ];

        $paginator = $listing->paginate($user, $filters, 12, null, $this->page);

        return [
            'views' => $paginator->items(),
            'paginator' => $paginator,
            'totalEndpoints' => $user->endpoints()->count(),
            'hasFilters' => trim($this->search) !== '' || $this->status !== 'all' || $this->sort !== 'status',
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
                'name' => 'Name (A–Z)',
                'expires' => 'Expiring soonest',
                'checked' => 'Recently checked',
                'created' => 'Newest added',
            ],
        ];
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
                    placeholder="Label, hostname or port"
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
                    <span wire:loading wire:target="search,status,sort,clearFilters" class="text-xs text-ink-muted" role="status">Updating…</span>
                </div>
            </div>
        </x-ui.card>

        @if (count($views) === 0)
            <div class="mt-4">
                <x-ui.empty-state
                    title="No endpoints match these filters"
                    description="Try a different search term or status filter. Your endpoints are still being monitored."
                    icon="search"
                >
                    <x-ui.button variant="secondary" wire:click="clearFilters">Clear filters</x-ui.button>
                </x-ui.empty-state>
            </div>
        @else
            {{-- Desktop table --}}
            <x-ui.card padding="p-0" class="mt-4 hidden md:block">
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-line">
                        <caption class="sr-only">Monitored endpoints with current status, expiry and actions</caption>
                        <thead class="bg-subtle/50">
                            <tr>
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
                                @php $endpoint = $view->endpoint; $report = $view->report; @endphp
                                <tr wire:key="endpoint-row-{{ $endpoint->id }}" class="hover:bg-subtle/30">
                                    <td class="cw-table-td">
                                        <a href="{{ route('endpoints.show', $endpoint) }}" wire:navigate class="font-semibold text-ink hover:text-brand-strong">{{ $view->name() }}</a>
                                        <p class="cw-mono mt-0.5 text-xs text-ink-muted">{{ $endpoint->target() }}</p>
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
                                                    <span wire:loading wire:target="checkNow({{ $endpoint->id }})">Requesting…</span>
                                                </x-ui.button>
                                            @else
                                                <a href="{{ route('endpoints.edit', $endpoint) }}" wire:navigate class="text-xs font-medium text-ink-muted underline decoration-line-strong underline-offset-2 hover:text-ink" title="This endpoint is paused. Enable it to run checks.">Paused — enable to check</a>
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
                @foreach ($views as $view)
                    @php $endpoint = $view->endpoint; $report = $view->report; @endphp
                    <x-ui.card padding="p-4" wire:key="endpoint-card-{{ $endpoint->id }}">
                        <div class="flex items-start justify-between gap-3">
                            <div class="min-w-0">
                                <a href="{{ route('endpoints.show', $endpoint) }}" wire:navigate class="block truncate text-sm font-semibold text-ink">{{ $view->name() }}</a>
                                <p class="cw-mono mt-0.5 truncate text-xs text-ink-muted">{{ $endpoint->target() }}</p>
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
                                    <span wire:loading wire:target="checkNow({{ $endpoint->id }})">Requesting…</span>
                                </x-ui.button>
                            @else
                                <span class="text-xs text-ink-muted">Paused — <a href="{{ route('endpoints.edit', $endpoint) }}" wire:navigate class="cw-link">enable to check</a></span>
                            @endif
                            <x-ui.button size="sm" variant="ghost" :href="route('endpoints.show', $endpoint)" wire:navigate class="ml-auto">Details</x-ui.button>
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
