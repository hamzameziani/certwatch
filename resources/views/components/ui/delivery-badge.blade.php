@props([
    'state',
    'resolved' => false,
])

@php
    use App\Enums\DeliveryState;

    $value = $state instanceof DeliveryState ? $state : DeliveryState::from((string) $state);

    $classes = match ($value) {
        DeliveryState::Sent => 'border-ok-line bg-ok-soft text-ok',
        DeliveryState::Failed => 'border-danger-line bg-danger-soft text-danger-strong',
        DeliveryState::Unknown => $resolved ? 'border-line-strong bg-subtle text-ink-soft' : 'border-warn-line bg-warn-soft text-warn',
        default => 'border-line-strong bg-subtle text-ink-soft',
    };

    $dot = match ($value) {
        DeliveryState::Sent => 'bg-ok shadow-[0_0_6px_rgb(52_211_153/0.9)]',
        DeliveryState::Failed => 'bg-danger shadow-[0_0_6px_rgb(251_113_133/0.9)]',
        DeliveryState::Unknown => $resolved ? 'bg-ink-muted' : 'bg-warn shadow-[0_0_6px_rgb(251_191_36/0.9)]',
        default => 'bg-ink-muted',
    };

    $label = match (true) {
        $value === DeliveryState::Sent => 'Sent to transport',
        $value === DeliveryState::Unknown && $resolved => 'Unknown (resolved)',
        default => $value->shortLabel(),
    };
@endphp

<span {{ $attributes->merge(['class' => "inline-flex items-center gap-1.5 whitespace-nowrap rounded-md border px-2 py-0.5 font-mono text-[0.66rem] font-semibold uppercase tracking-[0.06em] {$classes}"]) }}>
    <span class="h-1.5 w-1.5 shrink-0 rounded-full {{ $dot }}" aria-hidden="true"></span>
    {{ $label }}
</span>
