<?php

use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Validate;
use Livewire\Component;

new class extends Component {
    #[Locked]
    public bool $requiresConfirmation;

    #[Locked]
    public string $qrCodeSvg = '';

    #[Locked]
    public string $manualSetupKey = '';

    public bool $showVerificationStep = false;

    public bool $setupComplete = false;

    #[Validate('required|string|size:6', onUpdate: false)]
    public string $code = '';

    /**
     * Mount the component.
     */
    public function mount(bool $requiresConfirmation): void
    {
        $this->requiresConfirmation = $requiresConfirmation;
    }

    #[On('start-two-factor-setup')]
    public function startTwoFactorSetup(): void
    {
        if (auth()->user()->hasEnabledTwoFactorAuthentication()) {
            $this->dispatch('two-factor-enabled');

            return;
        }

        $enableTwoFactorAuthentication = app(EnableTwoFactorAuthentication::class);
        $enableTwoFactorAuthentication(auth()->user());

        $this->loadSetupData();
    }

    /**
     * Load the two-factor authentication setup data for the user.
     */
    private function loadSetupData(): void
    {
        $user = auth()->user()?->fresh();

        try {
            if (! $user || ! $user->two_factor_secret) {
                throw new Exception('Two-factor setup secret is not available.');
            }

            $this->qrCodeSvg = $user->twoFactorQrCodeSvg();
            $this->manualSetupKey = decrypt($user->two_factor_secret);
        } catch (Exception) {
            $this->addError('setupData', 'Failed to fetch setup data.');

            $this->reset('qrCodeSvg', 'manualSetupKey');
        }
    }

    /**
     * Show the two-factor verification step if necessary.
     */
    public function showVerificationIfNecessary(): void
    {
        if ($this->requiresConfirmation) {
            $this->showVerificationStep = true;

            $this->resetErrorBag();

            return;
        }

        $this->closeModal();
        $this->dispatch('two-factor-enabled');
    }

    /**
     * Confirm two-factor authentication for the user.
     */
    public function confirmTwoFactor(ConfirmTwoFactorAuthentication $confirmTwoFactorAuthentication): void
    {
        $this->validate();

        $confirmTwoFactorAuthentication(auth()->user(), $this->code);

        $this->setupComplete = true;

        $this->closeModal();

        $this->dispatch('two-factor-enabled');
    }

    /**
     * Reset two-factor verification state.
     */
    public function resetVerification(): void
    {
        $this->reset('code', 'showVerificationStep');

        $this->resetErrorBag();
    }

    /**
     * Close the two-factor authentication modal.
     */
    public function closeModal(): void
    {
        $this->reset(
            'code',
            'manualSetupKey',
            'qrCodeSvg',
            'showVerificationStep',
            'setupComplete',
        );

        $this->resetErrorBag();
    }

    /**
     * Get the current modal configuration state.
     */
    #[Computed]
    public function modalConfig(): array
    {
        if ($this->setupComplete) {
            return [
                'title' => __('Two-factor authentication enabled'),
                'description' => __('Two-factor authentication is now enabled. Scan the QR code or enter the setup key in your authenticator app.'),
                'buttonText' => __('Close'),
            ];
        }

        if ($this->showVerificationStep) {
            return [
                'title' => __('Verify authentication code'),
                'description' => __('Enter the 6-digit code from your authenticator app.'),
                'buttonText' => __('Continue'),
            ];
        }

        return [
            'title' => __('Enable two-factor authentication'),
            'description' => __('To finish enabling two-factor authentication, scan the QR code or enter the setup key in your authenticator app.'),
            'buttonText' => __('Continue'),
        ];
    }
}; ?>

<flux:modal
    name="two-factor-setup-modal"
    class="max-w-md md:min-w-md"
    @close="closeModal"
>
    <div class="space-y-6">
        <div class="flex flex-col items-center gap-3 text-center">
            <span class="flex h-11 w-11 items-center justify-center rounded-2xl border border-brand-line/60 bg-brand-soft text-brand" aria-hidden="true">
                <x-ui.icon name="shield" class="h-5 w-5" />
            </span>
            <div class="space-y-1">
                <h2 class="text-lg font-semibold tracking-[-0.02em] text-ink">{{ $this->modalConfig['title'] }}</h2>
                <p class="text-sm leading-6 text-ink-muted">{{ $this->modalConfig['description'] }}</p>
            </div>
        </div>

        @if ($showVerificationStep)
            <div class="space-y-5">
                <div
                    class="flex justify-center"
                    x-data
                    x-init="$nextTick(() => $el.querySelector('input')?.focus())"
                >
                    <flux:otp
                        name="code"
                        wire:model="code"
                        length="6"
                        label="OTP Code"
                        label:sr-only
                        class="mx-auto"
                    />
                </div>

                <div class="flex items-center gap-2.5">
                    <x-ui.button variant="secondary" type="button" class="flex-1" wire:click="resetVerification">
                        {{ __('Back') }}
                    </x-ui.button>

                    <x-ui.button
                        type="button"
                        class="flex-1"
                        wire:click="confirmTwoFactor"
                        x-bind:disabled="$wire.code.length < 6"
                    >
                        {{ __('Confirm') }}
                    </x-ui.button>
                </div>
            </div>
        @else
            @error('setupData')
                <x-ui.alert tone="danger" :title="$message" />
            @enderror

            <div class="flex justify-center">
                <div class="relative aspect-square w-full max-w-56 overflow-hidden rounded-xl border border-line bg-white">
                    @empty($qrCodeSvg)
                        <div class="absolute inset-0 flex items-center justify-center text-xs text-ink-muted">
                            {{ __('Preparing QR code…') }}
                        </div>
                    @else
                        <div class="flex h-full items-center justify-center p-3">
                            <div class="rounded bg-white p-1 [&>svg]:h-auto [&>svg]:w-full [&>svg]:max-w-full">
                                {!! $qrCodeSvg !!}
                            </div>
                        </div>
                    @endempty
                </div>
            </div>

            <x-ui.button
                type="button"
                class="w-full"
                :disabled="$errors->has('setupData')"
                wire:click="showVerificationIfNecessary"
            >
                {{ $this->modalConfig['buttonText'] }}
            </x-ui.button>

            <div class="space-y-3">
                <div class="flex items-center gap-3" aria-hidden="true">
                    <span class="h-px flex-1 bg-line"></span>
                    <span class="text-[0.6875rem] font-semibold uppercase tracking-[0.08em] text-ink-muted">{{ __('or, enter the code manually') }}</span>
                    <span class="h-px flex-1 bg-line"></span>
                </div>

                <div
                    class="flex items-stretch overflow-hidden rounded-lg border border-line-strong/80 bg-surface"
                    x-data="{
                        copied: false,
                        async copy() {
                            try {
                                await navigator.clipboard.writeText('{{ $manualSetupKey }}');
                                this.copied = true;
                                setTimeout(() => this.copied = false, 1500);
                            } catch (e) {
                                console.warn('Could not copy to clipboard');
                            }
                        }
                    }"
                >
                    @empty($manualSetupKey)
                        <div class="flex w-full items-center justify-center p-3 text-xs text-ink-muted">
                            {{ __('Loading…') }}
                        </div>
                    @else
                        <input
                            type="text"
                            readonly
                            value="{{ $manualSetupKey }}"
                            aria-label="{{ __('Manual setup key') }}"
                            class="w-full min-w-0 bg-transparent px-3 py-2.5 font-mono text-xs text-ink outline-none"
                        />

                        <button
                            type="button"
                            x-on:click="copy()"
                            class="flex w-10 shrink-0 items-center justify-center border-l border-line text-ink-muted transition-colors hover:bg-subtle hover:text-ink focus-visible:outline-offset-[-2px]"
                            :aria-label="copied ? '{{ __('Copied') }}' : '{{ __('Copy setup key') }}'"
                            aria-label="{{ __('Copy setup key') }}"
                        >
                            <x-ui.icon name="copy" class="h-4 w-4" x-show="!copied" />
                            <x-ui.icon name="check" class="h-4 w-4 text-ok" x-show="copied" x-cloak />
                        </button>
                    @endempty
                </div>
            </div>
        @endif
    </div>
</flux:modal>
