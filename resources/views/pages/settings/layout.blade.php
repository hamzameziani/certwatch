@props([
    'heading' => null,
    'subheading' => null,
])

@php
    $tabs = [
        ['route' => 'profile.edit', 'label' => __('Profile'), 'icon' => 'user'],
        ['route' => 'security.edit', 'label' => __('Security'), 'icon' => 'lock'],
        ['route' => 'appearance.edit', 'label' => __('Appearance'), 'icon' => 'moon'],
    ];
@endphp

<div class="w-full max-w-3xl">
    <nav class="-mt-1 flex gap-1 overflow-x-auto border-b border-line" aria-label="{{ __('Settings sections') }}">
        @foreach ($tabs as $tab)
            @php $current = request()->routeIs($tab['route']); @endphp
            <a href="{{ route($tab['route']) }}" wire:navigate
               @if ($current) aria-current="page" @endif
               class="-mb-px inline-flex shrink-0 items-center gap-2 border-b-2 px-3.5 py-2.5 text-sm transition-colors duration-150 {{ $current ? 'border-brand font-semibold text-brand-strong' : 'border-transparent font-medium text-ink-muted hover:border-line-strong hover:text-ink' }}">
                <x-ui.icon :name="$tab['icon']" class="h-4 w-4 {{ $current ? 'text-brand' : 'text-ink-muted' }}" />
                {{ $tab['label'] }}
            </a>
        @endforeach
    </nav>

    <div class="mt-7 space-y-6">
        @if ($heading)
            <div>
                <h2 class="text-lg font-semibold tracking-[-0.02em] text-ink">{{ $heading }}</h2>
                @if ($subheading)
                    <p class="mt-1 text-sm leading-6 text-ink-muted">{{ $subheading }}</p>
                @endif
            </div>
        @endif

        {{ $slot }}
    </div>
</div>
