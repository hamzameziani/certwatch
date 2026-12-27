@props([
    'status',
    'stale' => false,
])

@php
    use App\Enums\EndpointStatus;

    $value = $status instanceof EndpointStatus ? $status : EndpointStatus::from((string) $status);
    $tone = $value->tone();

    $classes = match ($tone) {
        'ok' => 'border-ok-line bg-ok-soft text-ok',
        'danger' => 'border-danger-line bg-danger-soft text-danger-strong',
        'warn' => 'border-warn-line bg-warn-soft text-warn',
        default => 'border-line-strong bg-subtle text-ink-soft',
    };

    $dot = match ($tone) {
        'ok' => 'bg-ok shadow-[0_0_6px_rgb(52_211_153/0.9)]',
        'danger' => 'bg-danger shadow-[0_0_6px_rgb(251_113_133/0.9)]',
        'warn' => 'bg-warn shadow-[0_0_6px_rgb(251_191_36/0.9)]',
        default => 'bg-ink-muted',
    };
@endphp

<span {{ $attributes->merge(['class' => "inline-flex items-center gap-1.5 whitespace-nowrap rounded-md border px-2 py-0.5 font-mono text-[0.66rem] font-semibold uppercase tracking-[0.06em] {$classes}"]) }}>
    <span class="h-1.5 w-1.5 shrink-0 rounded-full {{ $dot }}" aria-hidden="true"></span>
    {{ $value->label() }}
</span>
@if ($stale)
    <span class="inline-flex items-center gap-1.5 whitespace-nowrap rounded-md border border-warn-line bg-warn-soft px-2 py-0.5 font-mono text-[0.66rem] font-semibold uppercase tracking-[0.06em] text-warn">
        <span class="h-1.5 w-1.5 shrink-0 rounded-full bg-warn shadow-[0_0_6px_rgb(251_191_36/0.9)]" aria-hidden="true"></span>
        Stale
    </span>
@endif
