@props([
    'href' => '/',
    'compact' => false,
    'size' => 'md',
])

@php
    $nameSize = $size === 'lg' ? 'text-[1.2rem]' : 'text-[1.0625rem]';
@endphp

<a href="{{ $href }}" {{ $attributes->merge(['class' => 'group inline-flex items-center rounded-md focus-visible:outline-offset-4']) }}>
    <span class="flex flex-col leading-none">
        <span class="{{ $nameSize }} font-semibold tracking-[-0.025em] text-ink">Cert<span class="font-medium text-ink-soft">Watch</span></span>
        @unless ($compact)
            <span class="mt-[5px] font-mono text-[0.56rem] font-medium uppercase tracking-[0.16em] text-ink-muted">TLS certificate monitor</span>
        @endunless
    </span>
</a>
