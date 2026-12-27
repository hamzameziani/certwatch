@props([
    'status',
])

@if ($status)
    <x-ui.alert tone="success" {{ $attributes->merge(['class' => 'text-sm']) }}>
        {{ $status }}
    </x-ui.alert>
@endif
