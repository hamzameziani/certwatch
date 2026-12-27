@props([
    'value',
    'format' => 'Y-m-d H:i',
])

@if ($value)
    <time datetime="{{ $value->toIso8601String() }}" {{ $attributes->merge(['class' => 'whitespace-nowrap font-mono text-[0.92em] tracking-[-0.01em] tabular-nums']) }}>{{ $value->utc()->format($format) }} UTC</time>
@else
    <span {{ $attributes->merge(['class' => 'text-ink-muted']) }}>Not available</span>
@endif
