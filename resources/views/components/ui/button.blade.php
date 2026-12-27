@props([
    'variant' => 'primary',
    'size' => 'md',
    'href' => null,
    'type' => 'button',
])

@php
    $base = 'inline-flex items-center justify-center gap-2 whitespace-nowrap rounded-lg font-semibold tracking-[-0.005em] transition-[background-color,border-color,color,box-shadow] duration-150 focus-visible:outline-offset-2 disabled:cursor-not-allowed disabled:opacity-50';
    $sizes = [
        'sm' => 'h-8 px-3 text-xs',
        'md' => 'h-10 px-4 text-[0.8125rem]',
    ];
    $variants = [
        'primary' => 'bg-brand-strong text-[#03211e] shadow-[0_0_0_1px_rgb(94_234_212/0.3),0_10px_28px_-12px_rgb(45_212_191/0.65)] hover:bg-[#8ff5e3] active:bg-brand',
        'secondary' => 'border border-line-strong bg-raised text-ink shadow-[inset_0_1px_0_rgb(255_255_255/0.05)] hover:border-brand-line hover:bg-subtle hover:text-ink',
        'ghost' => 'text-ink-soft hover:bg-subtle hover:text-ink',
        'danger' => 'bg-danger-solid text-white shadow-[0_0_0_1px_rgb(251_113_133/0.25),0_10px_26px_-12px_rgb(200_30_74/0.7)] hover:bg-danger-solid-hover',
        'danger-ghost' => 'border border-danger-line bg-danger-soft/70 text-danger-strong hover:border-danger/70 hover:bg-danger-soft',
    ];
    $classes = trim($base.' '.($sizes[$size] ?? $sizes['md']).' '.($variants[$variant] ?? $variants['primary']));
@endphp

@if ($href)
    <a href="{{ $href }}" {{ $attributes->merge(['class' => $classes]) }}>
        {{ $slot }}
    </a>
@else
    <button type="{{ $type }}" {{ $attributes->merge(['class' => $classes]) }}>
        {{ $slot }}
    </button>
@endif
