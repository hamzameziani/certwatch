<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="dark">
    <head>
        @include('partials.head')
    </head>
    <body class="min-h-screen bg-canvas text-ink antialiased">
        <div class="flex min-h-svh flex-col">
            <header class="cw-rail border-b border-line">
                <div class="mx-auto flex h-16 w-full max-w-6xl items-center justify-between px-4 sm:px-6 lg:px-8">
                    <x-app-logo :href="route('home')" />
                    <p class="hidden font-mono text-[0.64rem] font-medium uppercase tracking-[0.16em] text-ink-muted sm:block">Self-hosted TLS certificate monitoring</p>
                </div>
            </header>

            <main id="main-content" class="flex flex-1 items-center justify-center px-4 py-10 sm:px-6 lg:py-14">
                <div class="w-full max-w-[28rem]">
                    <div class="cw-card overflow-hidden p-6 sm:p-8">
                        <div class="mb-6 flex items-center justify-between border-b border-line pb-4">
                            <span class="cw-eyebrow">Account access</span>
                            <x-ui.icon name="shield" class="h-4 w-4 text-brand/70" />
                        </div>

                        <div class="flex flex-col gap-6">
                            {{ $slot }}
                        </div>
                    </div>

                    <p class="mx-auto mt-5 max-w-sm text-center text-xs leading-5 text-ink-muted">
                        CertWatch observes publicly presented TLS certificates during a check. All times are UTC.
                    </p>
                </div>
            </main>
        </div>

        @persist('toast')
            <flux:toast.group>
                <flux:toast />
            </flux:toast.group>
        @endpersist

        @fluxScripts
    </body>
</html>
