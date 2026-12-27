@props([
    'title',
    'description' => null,
])

<div class="flex w-full flex-col">
    <h1 class="text-[1.5rem] font-semibold leading-tight tracking-[-0.028em] text-ink">{{ $title }}</h1>
    @if ($description)
        <p class="mt-1.5 text-sm leading-6 text-ink-muted">{{ $description }}</p>
    @endif
</div>
