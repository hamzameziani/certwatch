@props([
    'padding' => 'p-5',
])

<div {{ $attributes->merge(['class' => "cw-card {$padding}"]) }}>
    {{ $slot }}
</div>
