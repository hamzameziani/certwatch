<?php

use Livewire\Component;

new class extends Component {}; ?>

<section>
    <x-ui.card class="border-danger-line/80">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <h2 class="text-base font-semibold tracking-[-0.01em] text-ink">{{ __('Delete account') }}</h2>
                <p class="mt-1 text-sm leading-6 text-ink-muted">{{ __('Delete your account and all of its resources') }}</p>
            </div>

            <flux:modal.trigger name="confirm-user-deletion">
                <x-ui.button variant="danger-ghost" data-test="delete-user-button">
                    {{ __('Delete account') }}
                </x-ui.button>
            </flux:modal.trigger>
        </div>
    </x-ui.card>

    <livewire:pages::settings.delete-user-modal />
</section>
