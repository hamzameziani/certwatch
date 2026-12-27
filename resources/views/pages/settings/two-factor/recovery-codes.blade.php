<?php

use Laravel\Fortify\Actions\GenerateNewRecoveryCodes;
use Livewire\Attributes\Locked;
use Livewire\Component;

new class extends Component {
    #[Locked]
    public array $recoveryCodes = [];

    /**
     * Load the recovery codes so the user can view them.
     */
    public function viewRecoveryCodes(): void
    {
        $this->loadRecoveryCodes();
    }

    /**
     * Generate new recovery codes for the user.
     */
    public function regenerateRecoveryCodes(GenerateNewRecoveryCodes $generateNewRecoveryCodes): void
    {
        $generateNewRecoveryCodes(auth()->user());

        $this->loadRecoveryCodes();
    }

    /**
     * Load the recovery codes for the user.
     */
    private function loadRecoveryCodes(): void
    {
        $user = auth()->user();

        if ($user->hasEnabledTwoFactorAuthentication() && $user->two_factor_recovery_codes) {
            try {
                $this->recoveryCodes = json_decode(decrypt($user->two_factor_recovery_codes), true);
            } catch (Exception) {
                $this->addError('recoveryCodes', 'Failed to load recovery codes');

                $this->recoveryCodes = [];
            }
        }
    }
}; ?>

<div
    class="rounded-xl border border-line bg-subtle/45 p-4 sm:p-5"
    wire:cloak
    x-data="{ showRecoveryCodes: false }"
>
    <div class="flex items-start gap-3">
        <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl border border-line bg-surface text-ink-soft" aria-hidden="true">
            <x-ui.icon name="lock" class="h-4 w-4" />
        </span>
        <div class="min-w-0 flex-1">
            <h3 class="text-sm font-semibold text-ink">{{ __('2FA recovery codes') }}</h3>
            <p class="mt-1 text-sm leading-6 text-ink-muted">
                {{ __('Recovery codes let you regain access if you lose your 2FA device. Store them in a secure password manager.') }}
            </p>
        </div>
    </div>

    <div class="mt-4">
        <div class="flex flex-wrap items-center gap-2">
            <x-ui.button
                size="sm"
                variant="secondary"
                type="button"
                x-show="!showRecoveryCodes"
                wire:click="viewRecoveryCodes"
                x-on:click="showRecoveryCodes = true;"
                aria-expanded="false"
                aria-controls="recovery-codes-section"
            >
                <x-ui.icon name="eye" class="h-3.5 w-3.5" />
                {{ __('View recovery codes') }}
            </x-ui.button>

            <x-ui.button
                size="sm"
                variant="secondary"
                type="button"
                x-show="showRecoveryCodes"
                x-cloak
                x-on:click="showRecoveryCodes = false"
                aria-expanded="true"
                aria-controls="recovery-codes-section"
            >
                <x-ui.icon name="eye-off" class="h-3.5 w-3.5" />
                {{ __('Hide recovery codes') }}
            </x-ui.button>

            @if (filled($recoveryCodes))
                <x-ui.button
                    size="sm"
                    variant="ghost"
                    type="button"
                    x-show="showRecoveryCodes"
                    x-cloak
                    wire:click="regenerateRecoveryCodes"
                >
                    <x-ui.icon name="refresh" class="h-3.5 w-3.5" />
                    {{ __('Regenerate codes') }}
                </x-ui.button>
            @endif
        </div>

        <div
            x-show="showRecoveryCodes"
            x-cloak
            x-transition.opacity
            id="recovery-codes-section"
            class="mt-3"
            x-bind:aria-hidden="!showRecoveryCodes"
        >
            @error('recoveryCodes')
                <x-ui.alert tone="danger" :title="$message" />
            @enderror

            @if (filled($recoveryCodes))
                <div
                    class="grid gap-x-6 gap-y-1 rounded-lg border border-line bg-surface p-4 font-mono text-sm text-ink sm:grid-cols-2"
                    role="list"
                    aria-label="{{ __('Recovery codes') }}"
                >
                    @foreach ($recoveryCodes as $code)
                        <div
                            role="listitem"
                            class="select-text py-0.5"
                            wire:loading.class="opacity-50 animate-pulse"
                        >
                            {{ $code }}
                        </div>
                    @endforeach
                </div>
                <p class="mt-2.5 text-xs leading-5 text-ink-muted">
                    {{ __('Each recovery code can be used once to access your account and will be removed after use. If you need more, click Regenerate codes above.') }}
                </p>
            @endif
        </div>
    </div>
</div>
