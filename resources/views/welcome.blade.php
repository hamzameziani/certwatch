<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        @include('partials.head')
    </head>
    <body class="min-h-screen bg-canvas text-ink antialiased">
        <div class="flex min-h-screen flex-col">
            <header class="border-b border-line bg-surface">
                <div class="mx-auto flex h-16 w-full max-w-5xl items-center justify-between px-4 sm:px-6">
                    <x-app-logo :href="route('home')" />
                    <nav class="flex items-center gap-2" aria-label="Account">
                        @auth
                            <x-ui.button :href="route('dashboard')" size="sm">Go to dashboard</x-ui.button>
                        @else
                            <x-ui.button :href="route('login')" variant="ghost" size="sm">Log in</x-ui.button>
                            @if (Route::has('register'))
                                <x-ui.button :href="route('register')" size="sm">Create account</x-ui.button>
                            @endif
                        @endauth
                    </nav>
                </div>
            </header>

            <main class="mx-auto flex w-full max-w-5xl flex-1 flex-col justify-center px-4 py-14 sm:px-6 lg:py-20">
                <div class="grid items-start gap-10 lg:grid-cols-[1.15fr_0.85fr] lg:gap-14">
                    <div>
                        <p class="text-xs font-semibold uppercase tracking-[0.1em] text-brand-strong">TLS certificate monitoring</p>
                        <h1 class="mt-3 text-3xl font-semibold tracking-tight text-ink sm:text-4xl sm:leading-[1.15]">
                            Know about certificate problems before your visitors do.
                        </h1>
                        <p class="mt-4 max-w-xl text-base leading-7 text-ink-soft">
                            CertWatch checks the TLS certificates on your public hostnames on a schedule, distinguishes what a server presented from what independently verifies, and emails you when a certificate is expiring, invalid, or unreachable.
                        </p>

                        <div class="mt-7 flex flex-wrap items-center gap-3">
                            @auth
                                <x-ui.button :href="route('dashboard')">Open dashboard</x-ui.button>
                            @else
                                @if (Route::has('register'))
                                    <x-ui.button :href="route('register')">Start monitoring</x-ui.button>
                                @endif
                                <x-ui.button :href="route('login')" variant="secondary">Log in</x-ui.button>
                            @endauth
                        </div>

                        <dl class="mt-10 grid gap-6 sm:grid-cols-3">
                            <div class="border-l-2 border-brand-line pl-4">
                                <dt class="text-sm font-semibold text-ink">Verified checks</dt>
                                <dd class="mt-1 text-sm leading-6 text-ink-muted">An unverified observation and an independent verified handshake are compared, so mismatched or untrusted certificates are never reported healthy.</dd>
                            </div>
                            <div class="border-l-2 border-brand-line pl-4">
                                <dt class="text-sm font-semibold text-ink">Honest alerts</dt>
                                <dd class="mt-1 text-sm leading-6 text-ink-muted">Expiry thresholds, incident and recovery emails, with a delivery history that separates transport acceptance from inbox delivery.</dd>
                            </div>
                            <div class="border-l-2 border-brand-line pl-4">
                                <dt class="text-sm font-semibold text-ink">Safe by default</dt>
                                <dd class="mt-1 text-sm leading-6 text-ink-muted">Public hostnames only, fail-closed destination checks against private and reserved networks, and pinned connections.</dd>
                            </div>
                        </dl>
                    </div>

                    <aside class="rounded-lg border border-line bg-surface p-6 shadow-card" aria-label="What CertWatch monitors">
                        <h2 class="text-sm font-semibold text-ink">What it watches</h2>
                        <ul class="mt-4 space-y-3 text-sm leading-6 text-ink-soft">
                            <li class="flex gap-2.5"><x-ui.icon name="check" class="mt-1 h-4 w-4 shrink-0 text-brand" />Public hostnames on ports 443 and 8443</li>
                            <li class="flex gap-2.5"><x-ui.icon name="check" class="mt-1 h-4 w-4 shrink-0 text-brand" />Leaf validity dates, issuer, subject, SANs and SHA-256 fingerprint</li>
                            <li class="flex gap-2.5"><x-ui.icon name="check" class="mt-1 h-4 w-4 shrink-0 text-brand" />Expiry thresholds of 30, 14, 7 and 1 day by default</li>
                            <li class="flex gap-2.5"><x-ui.icon name="check" class="mt-1 h-4 w-4 shrink-0 text-brand" />Incident and recovery emails to your verified account address</li>
                        </ul>
                        <div class="mt-6 rounded-md border border-line bg-subtle/60 p-3.5 text-xs leading-5 text-ink-muted">
                            <p class="font-semibold text-ink-soft">What it does not do</p>
                            <p class="mt-1">CertWatch observes the certificate presented by the address contacted during a check. It does not check revocation (OCSP/CRL), every server address or region, and it never calls a certificate universally secure.</p>
                        </div>
                    </aside>
                </div>
            </main>

            <footer class="border-t border-line bg-surface">
                <div class="mx-auto flex w-full max-w-5xl flex-col gap-1 px-4 py-5 text-xs text-ink-muted sm:flex-row sm:items-center sm:justify-between sm:px-6">
                    <p>CertWatch — self-hosted TLS certificate monitoring. All times are UTC.</p>
                    <p>CertWatch is a working name.</p>
                </div>
            </footer>
        </div>
    </body>
</html>
