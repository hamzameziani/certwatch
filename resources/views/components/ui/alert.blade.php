@props([
    'tone' => 'info',
    'title' => null,
])

@php
    $styles = match ($tone) {
        'success' => ['border-ok-line/80 bg-ok-soft/80 text-ok', 'check', 'border-ok-line bg-ok-soft text-ok'],
        'warn' => ['border-warn-line/80 bg-warn-soft/80 text-warn', 'warning', 'border-warn-line bg-warn-soft text-warn'],
        'danger' => ['border-danger-line/80 bg-danger-soft/80 text-danger-strong', 'warning', 'border-danger-line bg-danger-soft text-danger'],
        default => ['border-brand-line/80 bg-brand-soft/80 text-brand-strong', 'info', 'border-brand-line bg-brand-soft text-brand-strong'],
    };
    $role = in_array($tone, ['danger', 'warn'], true) ? 'alert' : 'status';
@endphp

<div role="{{ $role }}" {{ $attributes->merge(['class' => "flex items-start gap-3 rounded-xl border px-4 py-3.5 text-sm shadow-[inset_0_1px_0_rgb(255_255_255/0.03)] {$styles[0]}"]) }}>
    <span class="mt-0.5 flex h-6 w-6 shrink-0 items-center justify-center rounded-md border {{ $styles[2] }}" aria-hidden="true">
        <x-ui.icon :name="$styles[1]" class="h-3.5 w-3.5" />
    </span>
    <div class="min-w-0 flex-1">
        @if ($title)
            <p class="font-semibold">{{ $title }}</p>
        @endif
        <div class="{{ $title ? 'mt-0.5' : '' }} leading-6">{{ $slot }}</div>
    </div>
</div>
