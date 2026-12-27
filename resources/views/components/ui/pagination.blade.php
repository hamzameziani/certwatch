@props([
    'paginator',
    'label' => 'items',
])

@php
    $current = $paginator->currentPage();
    $last = max(1, $paginator->lastPage());
    $start = max(1, $current - 2);
    $end = min($last, $current + 2);
    $link = 'inline-flex h-8 min-w-8 items-center justify-center rounded-md border border-line bg-surface/70 px-2.5 font-mono text-[0.7rem] font-medium text-ink-soft transition-colors hover:border-brand-line hover:text-ink';
    $disabled = 'inline-flex h-8 min-w-8 items-center justify-center rounded-md border border-line/60 px-2.5 font-mono text-[0.7rem] font-medium text-ink-muted/45';
@endphp

@if ($paginator->hasPages() || $paginator->total() > 0)
    <nav aria-label="Pagination" {{ $attributes->merge(['class' => 'flex flex-col gap-3 border-t border-line px-4 py-3.5 sm:flex-row sm:items-center sm:justify-between']) }}>
        <p class="font-mono text-[0.68rem] uppercase tracking-[0.1em] text-ink-muted">
            @if ($paginator->total() === 0)
                No {{ $label }}
            @else
                Showing <span class="font-semibold text-ink-soft">{{ $paginator->firstItem() }}&ndash;{{ $paginator->lastItem() }}</span>
                of <span class="font-semibold text-ink-soft">{{ $paginator->total() }}</span> {{ $label }}
            @endif
        </p>

        @if ($paginator->hasPages())
            <ul class="flex flex-wrap items-center gap-1">
                <li>
                    @if ($paginator->onFirstPage())
                        <span class="{{ $disabled }}" aria-disabled="true">Previous</span>
                    @else
                        <a href="{{ $paginator->previousPageUrl() }}" rel="prev" class="{{ $link }}">Previous</a>
                    @endif
                </li>

                @if ($start > 1)
                    <li><a href="{{ $paginator->url(1) }}" class="{{ $link }}" aria-label="Page 1">1</a></li>
                    @if ($start > 2)<li class="px-1 font-mono text-xs text-ink-muted" aria-hidden="true">&hellip;</li>@endif
                @endif

                @for ($page = $start; $page <= $end; $page++)
                    <li>
                        @if ($page === $current)
                            <span aria-current="page" class="inline-flex h-8 min-w-8 items-center justify-center rounded-md bg-brand-strong px-2.5 font-mono text-[0.7rem] font-semibold text-[#03211e]">{{ $page }}</span>
                        @else
                            <a href="{{ $paginator->url($page) }}" class="{{ $link }}" aria-label="Page {{ $page }}">{{ $page }}</a>
                        @endif
                    </li>
                @endfor

                @if ($end < $last)
                    @if ($end < $last - 1)<li class="px-1 font-mono text-xs text-ink-muted" aria-hidden="true">&hellip;</li>@endif
                    <li><a href="{{ $paginator->url($last) }}" class="{{ $link }}" aria-label="Page {{ $last }}">{{ $last }}</a></li>
                @endif

                <li>
                    @if ($paginator->hasMorePages())
                        <a href="{{ $paginator->nextPageUrl() }}" rel="next" class="{{ $link }}">Next</a>
                    @else
                        <span class="{{ $disabled }}" aria-disabled="true">Next</span>
                    @endif
                </li>
            </ul>
        @endif
    </nav>
@endif
