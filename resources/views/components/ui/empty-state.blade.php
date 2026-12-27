@props([
    'title',
    'description' => null,
    'icon' => 'shield',
])

<div {{ $attributes->merge(['class' => 'cw-card flex flex-col items-center justify-center overflow-hidden px-6 py-14 text-center']) }}>
    <div class="cw-glow-top pointer-events-none absolute inset-0" aria-hidden="true"></div>
    <span class="relative flex h-14 w-14 items-center justify-center rounded-2xl border border-brand-line bg-brand-soft text-brand-strong shadow-[0_0_36px_-10px_rgb(45_212_191/0.55)]" aria-hidden="true">
        <x-ui.icon :name="$icon" class="h-6 w-6" />
    </span>
    <h2 class="relative mt-5 text-lg font-semibold tracking-[-0.02em] text-ink">{{ $title }}</h2>
    @if ($description)
        <p class="relative mt-2 max-w-md text-sm leading-6 text-ink-muted">{{ $description }}</p>
    @endif
    @if ($slot->isNotEmpty())
        <div class="relative mt-6 flex flex-wrap items-center justify-center gap-2">
            {{ $slot }}
        </div>
    @endif
</div>
