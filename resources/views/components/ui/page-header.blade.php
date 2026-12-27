@props([
    'title',
    'description' => null,
    'eyebrow' => null,
])

<div {{ $attributes->merge(['class' => 'mb-7 flex flex-col gap-5 sm:flex-row sm:items-end sm:justify-between']) }}>
    <div class="min-w-0">
        @if ($eyebrow)
            <p class="cw-eyebrow mb-3">{{ $eyebrow }}</p>
        @endif
        <h1 class="text-[1.75rem] font-semibold leading-[1.1] tracking-[-0.035em] text-ink sm:text-[2.1rem]">{{ $title }}</h1>
        @if ($description)
            <p class="mt-2.5 max-w-2xl text-sm leading-6 text-ink-muted">{{ $description }}</p>
        @endif
    </div>
    @if (isset($actions) && $actions->isNotEmpty())
        <div class="flex shrink-0 flex-wrap items-center gap-2">
            {{ $actions }}
        </div>
    @endif
</div>
