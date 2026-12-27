<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="dark">
    <head>
        @include('partials.head')
    </head>
    <body class="min-h-screen bg-canvas text-ink antialiased">
        <a href="#main-content" class="sr-only focus:not-sr-only focus:fixed focus:left-4 focus:top-4 focus:z-50 focus:rounded-lg focus:bg-brand-strong focus:px-4 focus:py-2 focus:text-sm focus:font-semibold focus:text-[#03211e]">
            Skip to main content
        </a>

        @php
            $navItems = [
                ['route' => 'dashboard', 'active' => 'dashboard', 'label' => 'Dashboard', 'icon' => 'dashboard'],
                ['route' => 'endpoints.index', 'active' => 'endpoints.*', 'label' => 'Endpoints', 'icon' => 'shield'],
                ['route' => 'alerts.index', 'active' => 'alerts.*', 'label' => 'Alerts', 'icon' => 'bell'],
            ];
            $operationsActive = request()->routeIs('operations.*');
        @endphp

        <div
            x-data="{
                navOpen: false,
                now: new Date(),
                get utcTime() { return this.now.toISOString().slice(11, 19); },
                get utcDate() { return this.now.toISOString().slice(0, 10); },
            }"
            x-init="setInterval(() => { now = new Date() }, 1000)"
            x-on:keydown.escape.window="navOpen = false"
        >
            {{-- Desktop sidebar --}}
            <aside class="cw-rail fixed inset-y-0 left-0 z-30 hidden w-64 flex-col border-r border-line lg:flex" aria-label="Sidebar">
                <div class="flex h-16 shrink-0 items-center border-b border-line px-5">
                    <x-app-logo :href="route('dashboard')" wire:navigate />
                </div>

                <nav class="flex-1 overflow-y-auto px-3 py-5" aria-label="Primary">
                    <p class="cw-kicker px-3 pb-2">Monitor</p>
                    <ul class="space-y-1">
                        @foreach ($navItems as $item)
                            @php $current = request()->routeIs($item['active']); @endphp
                            <li>
                                <a href="{{ route($item['route']) }}" wire:navigate
                                   @if ($current) aria-current="page" @endif
                                   class="group relative flex items-center gap-3 rounded-lg px-3 py-2 text-sm transition-[background-color,color] duration-150 {{ $current ? 'bg-brand-soft font-semibold text-brand-strong ring-1 ring-inset ring-brand-line/60' : 'font-medium text-ink-soft hover:bg-subtle/80 hover:text-ink' }}">
                                    @if ($current)
                                        <span class="absolute inset-y-2 left-0 w-[2px] rounded-full bg-brand shadow-[0_0_10px_rgb(45_212_191/0.8)]" aria-hidden="true"></span>
                                    @endif
                                    <x-ui.icon :name="$item['icon']" class="h-[1.1rem] w-[1.1rem] shrink-0 {{ $current ? 'text-brand' : 'text-ink-muted transition-colors group-hover:text-ink-soft' }}" />
                                    {{ $item['label'] }}
                                </a>
                            </li>
                        @endforeach
                    </ul>

                    <p class="cw-kicker px-3 pb-2 pt-6">System</p>
                    <ul class="space-y-1">
                        <li>
                            <a href="{{ route('operations.index') }}" wire:navigate
                               @if ($operationsActive) aria-current="page" @endif
                               class="group relative flex items-center gap-3 rounded-lg px-3 py-2 text-sm transition-[background-color,color] duration-150 {{ $operationsActive ? 'bg-brand-soft font-semibold text-brand-strong ring-1 ring-inset ring-brand-line/60' : 'font-medium text-ink-soft hover:bg-subtle/80 hover:text-ink' }}">
                                @if ($operationsActive)
                                    <span class="absolute inset-y-2 left-0 w-[2px] rounded-full bg-brand shadow-[0_0_10px_rgb(45_212_191/0.8)]" aria-hidden="true"></span>
                                @endif
                                <x-ui.icon name="activity" class="h-[1.1rem] w-[1.1rem] shrink-0 {{ $operationsActive ? 'text-brand' : 'text-ink-muted transition-colors group-hover:text-ink-soft' }}" />
                                Operations
                            </a>
                        </li>
                    </ul>
                </nav>

                <div class="shrink-0 border-t border-line">
                    <div class="flex items-center justify-between gap-2 px-5 py-3">
                        <span class="cw-kicker">UTC</span>
                        <span class="font-mono text-xs tabular-nums text-ink-soft" aria-label="Current UTC date and time">
                            <span class="text-ink-muted" x-text="utcDate">{{ now()->utc()->format('Y-m-d') }}</span>
                            <span class="ml-1.5 text-ink" x-text="utcTime">{{ now()->utc()->format('H:i:s') }}</span>
                        </span>
                    </div>

                    <div class="border-t border-line px-3 py-3">
                        <div class="flex items-center gap-2.5 px-1.5 py-1.5">
                            <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg border border-brand-line/60 bg-brand-soft font-mono text-[0.7rem] font-semibold text-brand-strong" aria-hidden="true">{{ auth()->user()->initials() }}</span>
                            <div class="min-w-0 flex-1">
                                <p class="truncate text-[0.8125rem] font-semibold text-ink">{{ auth()->user()->name }}</p>
                                <p class="truncate text-xs text-ink-muted">{{ auth()->user()->email }}</p>
                            </div>
                        </div>
                        <div class="mt-2 grid grid-cols-2 gap-1.5">
                            <a href="{{ route('profile.edit') }}" wire:navigate aria-label="Settings" title="Settings" class="inline-flex items-center justify-center gap-1.5 rounded-lg border border-line bg-surface/70 px-2 py-1.5 text-xs font-medium text-ink-soft transition-colors hover:border-line-strong hover:bg-raised hover:text-ink">
                                <x-ui.icon name="settings" class="h-3.5 w-3.5 text-ink-muted" />
                                Settings
                            </a>
                            <form method="POST" action="{{ route('logout') }}" class="contents">
                                @csrf
                                <button type="submit" class="inline-flex w-full items-center justify-center gap-1.5 rounded-lg border border-line bg-surface/70 px-2 py-1.5 text-xs font-medium text-ink-soft transition-colors hover:border-line-strong hover:bg-raised hover:text-ink" data-test="logout-button">
                                    <x-ui.icon name="logout" class="h-3.5 w-3.5 text-ink-muted" />
                                    Log out
                                </button>
                            </form>
                        </div>
                    </div>
                </div>
            </aside>

            {{-- Mobile top bar --}}
            <header class="cw-rail sticky top-0 z-30 flex h-14 items-center justify-between border-b border-line px-4 lg:hidden">
                <x-app-logo :href="route('dashboard')" compact wire:navigate />
                <div class="flex items-center gap-3">
                    <span class="hidden font-mono text-[0.7rem] tabular-nums text-ink-muted sm:inline" x-text="utcTime">{{ now()->utc()->format('H:i:s') }}</span>
                    <button type="button"
                            x-on:click="navOpen = true"
                            aria-controls="mobile-navigation"
                            x-bind:aria-expanded="navOpen.toString()"
                            class="inline-flex h-10 w-10 items-center justify-center rounded-lg border border-line bg-surface/70 text-ink-soft transition-colors hover:border-line-strong hover:bg-raised hover:text-ink">
                        <span class="sr-only">Open navigation menu</span>
                        <x-ui.icon name="menu" class="h-5 w-5" />
                    </button>
                </div>
            </header>

            {{-- Mobile drawer --}}
            <div x-show="navOpen" x-cloak class="fixed inset-0 z-40 lg:hidden" role="dialog" aria-modal="true" aria-label="Navigation">
                <div class="absolute inset-0 bg-void/80 backdrop-blur-sm" x-on:click="navOpen = false" aria-hidden="true"></div>
                <div id="mobile-navigation" class="cw-rail absolute inset-y-0 left-0 flex w-72 max-w-[85vw] flex-col border-r border-line shadow-float">
                    <div class="flex h-14 shrink-0 items-center justify-between border-b border-line px-4">
                        <x-app-logo :href="route('dashboard')" compact wire:navigate />
                        <button type="button" x-on:click="navOpen = false" class="inline-flex h-10 w-10 items-center justify-center rounded-lg border border-line bg-surface/70 text-ink-soft transition-colors hover:border-line-strong hover:text-ink">
                            <span class="sr-only">Close navigation menu</span>
                            <x-ui.icon name="x" class="h-5 w-5" />
                        </button>
                    </div>
                    <nav class="flex-1 overflow-y-auto px-3 py-4" aria-label="Primary mobile">
                        <p class="cw-kicker px-3 pb-2">Monitor</p>
                        <ul class="space-y-1">
                            @foreach ($navItems as $item)
                                @php $current = request()->routeIs($item['active']); @endphp
                                <li>
                                    <a href="{{ route($item['route']) }}" wire:navigate
                                       @if ($current) aria-current="page" @endif
                                       class="relative flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm {{ $current ? 'bg-brand-soft font-semibold text-brand-strong ring-1 ring-inset ring-brand-line/60' : 'font-medium text-ink-soft hover:bg-subtle/80 hover:text-ink' }}">
                                        @if ($current)
                                            <span class="absolute inset-y-2 left-0 w-[2px] rounded-full bg-brand" aria-hidden="true"></span>
                                        @endif
                                        <x-ui.icon :name="$item['icon']" class="h-[1.15rem] w-[1.15rem] shrink-0 {{ $current ? 'text-brand' : 'text-ink-muted' }}" />
                                        {{ $item['label'] }}
                                    </a>
                                </li>
                            @endforeach
                        </ul>
                        <p class="cw-kicker px-3 pb-2 pt-5">System</p>
                        <ul class="space-y-1">
                            <li>
                                <a href="{{ route('operations.index') }}" wire:navigate
                                   @if ($operationsActive) aria-current="page" @endif
                                   class="relative flex items-center gap-3 rounded-lg px-3 py-2.5 text-sm {{ $operationsActive ? 'bg-brand-soft font-semibold text-brand-strong ring-1 ring-inset ring-brand-line/60' : 'font-medium text-ink-soft hover:bg-subtle/80 hover:text-ink' }}">
                                    @if ($operationsActive)
                                        <span class="absolute inset-y-2 left-0 w-[2px] rounded-full bg-brand" aria-hidden="true"></span>
                                    @endif
                                    <x-ui.icon name="activity" class="h-[1.15rem] w-[1.15rem] shrink-0 {{ $operationsActive ? 'text-brand' : 'text-ink-muted' }}" />
                                    Operations
                                </a>
                            </li>
                        </ul>
                    </nav>
                    <div class="shrink-0 border-t border-line">
                        <div class="flex items-center justify-between gap-2 px-5 py-2.5">
                            <span class="cw-kicker">UTC</span>
                            <span class="font-mono text-xs tabular-nums text-ink-soft">
                                <span class="text-ink-muted" x-text="utcDate">{{ now()->utc()->format('Y-m-d') }}</span>
                                <span class="ml-1.5 text-ink" x-text="utcTime">{{ now()->utc()->format('H:i:s') }}</span>
                            </span>
                        </div>
                        <div class="border-t border-line px-3 py-3">
                            <div class="flex items-center gap-2.5 px-1.5 pb-2">
                                <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg border border-brand-line/60 bg-brand-soft font-mono text-[0.7rem] font-semibold text-brand-strong" aria-hidden="true">{{ auth()->user()->initials() }}</span>
                                <div class="min-w-0 flex-1">
                                    <p class="truncate text-[0.8125rem] font-semibold text-ink">{{ auth()->user()->name }}</p>
                                    <p class="truncate text-xs text-ink-muted">{{ auth()->user()->email }}</p>
                                </div>
                            </div>
                            <div class="grid grid-cols-2 gap-1.5">
                                <a href="{{ route('profile.edit') }}" wire:navigate class="inline-flex items-center justify-center gap-1.5 rounded-lg border border-line bg-surface/70 px-2 py-2 text-xs font-medium text-ink-soft hover:border-line-strong hover:bg-raised hover:text-ink">
                                    <x-ui.icon name="settings" class="h-3.5 w-3.5 text-ink-muted" />
                                    Settings
                                </a>
                                <form method="POST" action="{{ route('logout') }}" class="contents">
                                    @csrf
                                    <button type="submit" class="inline-flex w-full items-center justify-center gap-1.5 rounded-lg border border-line bg-surface/70 px-2 py-2 text-xs font-medium text-ink-soft hover:border-line-strong hover:bg-raised hover:text-ink">
                                        <x-ui.icon name="logout" class="h-3.5 w-3.5 text-ink-muted" />
                                        Log out
                                    </button>
                                </form>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            {{-- Main content --}}
            <div class="flex min-h-screen flex-col lg:pl-64">
                <main id="main-content" tabindex="-1" class="mx-auto w-full max-w-6xl flex-1 px-4 pb-4 pt-6 focus:outline-none sm:px-6 lg:px-10 lg:pt-10">
                    {{ $slot }}
                </main>
                <footer class="mx-auto w-full max-w-6xl px-4 pb-9 sm:px-6 lg:px-10">
                    <div class="mt-6 flex flex-col gap-1 border-t border-line/80 pt-5 text-xs leading-5 text-ink-muted sm:flex-row sm:items-center sm:justify-between sm:gap-6">
                        <p class="max-w-3xl">CertWatch observes the certificate presented by the address contacted during a check. All times are UTC. It does not check revocation or guarantee that a certificate is secure everywhere.</p>
                        <p class="shrink-0 font-mono text-[0.66rem] uppercase tracking-[0.14em] text-ink-muted/80">Precision Observatory</p>
                    </div>
                </footer>
            </div>
        </div>

        @persist('toast')
            <flux:toast.group>
                <flux:toast />
            </flux:toast.group>
        @endpersist

        @fluxScripts
    </body>
</html>
