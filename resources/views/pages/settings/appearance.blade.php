<?php

use Livewire\Component;
use Livewire\Attributes\Title;

new #[Title('Appearance settings')] class extends Component {
    //
}; ?>

<section class="w-full">
    @include('partials.settings-heading')

    <x-pages::settings.layout>
        <x-ui.card>
            <div class="mb-5">
                <h2 class="text-base font-semibold tracking-[-0.01em] text-ink">{{ __('Appearance') }}</h2>
                <p class="mt-1 text-sm leading-6 text-ink-muted">{{ __('CertWatch ships with one carefully tuned theme, built for long sessions reading certificate data.') }}</p>
            </div>

            <div class="flex items-start gap-4 rounded-xl border border-brand-line bg-brand-soft/45 p-4">
                <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl border border-brand-line/60 bg-surface text-brand" aria-hidden="true">
                    <x-ui.icon name="moon" class="h-5 w-5" />
                </span>
                <div class="min-w-0 flex-1">
                    <div class="flex flex-wrap items-center gap-2">
                        <p class="text-sm font-semibold text-ink">{{ __('Precision Observatory — dark theme') }}</p>
                        <span class="inline-flex items-center gap-1 rounded-full border border-ok-line bg-ok-soft px-2 py-0.5 text-[0.6875rem] font-semibold text-ok">
                            <x-ui.icon name="check" class="h-3 w-3" />
                            {{ __('Active') }}
                        </span>
                    </div>
                    <p class="mt-1 text-sm leading-6 text-ink-soft">
                        {{ __('A deep ink canvas with a faint measurement grid, layered slate panels, hairline borders and one mint-teal accent. Healthy, warning, critical and unknown states use dedicated semantic colours, always paired with a text label.') }}
                    </p>
                </div>
            </div>

            <h3 class="cw-kicker mt-6">{{ __('Core palette') }}</h3>
            <ul class="mt-3 grid grid-cols-2 gap-2 sm:grid-cols-3" role="list">
                @foreach ([
                    ['label' => __('Canvas'), 'token' => '--color-canvas'],
                    ['label' => __('Surface'), 'token' => '--color-surface'],
                    ['label' => __('Accent'), 'token' => '--color-brand'],
                    ['label' => __('Healthy'), 'token' => '--color-ok'],
                    ['label' => __('Warning / stale'), 'token' => '--color-warn'],
                    ['label' => __('Critical'), 'token' => '--color-danger'],
                ] as $swatch)
                    <li class="flex items-center gap-2.5 rounded-lg border border-line bg-void/50 px-3 py-2">
                        <span class="h-5 w-5 shrink-0 rounded-md border border-line-strong" style="background-color: var({{ $swatch['token'] }})" aria-hidden="true"></span>
                        <span class="min-w-0 truncate text-xs font-medium text-ink-soft">{{ $swatch['label'] }}</span>
                    </li>
                @endforeach
            </ul>

            <div class="mt-5 space-y-2 border-t border-line pt-4 text-xs leading-5 text-ink-muted">
                <p>{{ __('CertWatch always uses this dark theme, regardless of your operating system colour setting. A separate light theme is not available yet.') }}</p>
                <p>{{ __('Interface type uses your system font stack, so no font is downloaded from a third party.') }}</p>
            </div>
        </x-ui.card>
    </x-pages::settings.layout>
</section>
