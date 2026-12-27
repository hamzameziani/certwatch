@props([
    'label',
    'value',
    'hint' => null,
    'tone' => 'neutral',
    'href' => null,
    'icon' => null,
])

@php
    $valueTone = match ($tone) {
        'danger' => 'text-danger',
        'warn' => 'text-warn',
        'ok' => 'text-ok',
        'brand' => 'text-brand-strong',
        default => 'text-ink',
    };
    $iconTone = match ($tone) {
        'danger' => 'border-danger-line bg-danger-soft text-danger',
        'warn' => 'border-warn-line bg-warn-soft text-warn',
        'ok' => 'border-ok-line bg-ok-soft text-ok',
        'brand' => 'border-brand-line bg-brand-soft text-brand-strong',
        default => 'border-line bg-subtle text-ink-muted',
    };
    $accent = match ($tone) {
        'danger' => 'via-danger/70',
        'warn' => 'via-warn/70',
        'ok' => 'via-ok/70',
        'brand' => 'via-brand/70',
        default => 'via-line-strong',
    };
    $tag = $href ? 'a' : 'div';
@endphp

<{{ $tag }} @if ($href) href="{{ $href }}" @endif {{ $attributes->merge(['class' => 'cw-card group block overflow-hidden p-4 '.($href ? 'transition-[border-color,box-shadow] duration-150 hover:border-brand-line/70 hover:shadow-float' : '')]) }}>
    <span aria-hidden="true" class="pointer-events-none absolute inset-x-0 top-0 h-px bg-gradient-to-r from-transparent {{ $accent }} to-transparent"></span>
    <div class="flex items-start justify-between gap-3">
        <p class="cw-kicker pt-1">{{ $label }}</p>
        @if ($icon)
            <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg border {{ $iconTone }}" aria-hidden="true">
                <x-ui.icon :name="$icon" class="h-4 w-4" />
            </span>
        @endif
    </div>
    <p class="mt-3 text-[2rem] font-semibold leading-none tabular-nums tracking-[-0.04em] {{ $valueTone }}">{{ $value }}</p>
    @if ($hint)
        <p class="mt-2.5 text-xs leading-5 text-ink-muted">{{ $hint }}</p>
    @endif
</{{ $tag }}>
