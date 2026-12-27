<x-layouts::auth :title="__('Two-factor authentication')">
    <div
        class="relative w-full"
        x-cloak
        x-data="{
            showRecoveryInput: @js($errors->has('recovery_code')),
            code: '',
            recovery_code: '',
            focusOtp() {
                this.$nextTick(() => this.$refs.otp?.querySelector('input')?.focus());
            },
            init() {
                if (! this.showRecoveryInput) {
                    this.focusOtp();
                }
            },
            toggleInput() {
                this.showRecoveryInput = !this.showRecoveryInput;

                this.code = '';
                this.recovery_code = '';

                $nextTick(() => {
                    this.showRecoveryInput
                        ? this.$refs.recovery_code?.focus()
                        : this.focusOtp();
                });
            },
        }"
    >
        <div x-show="!showRecoveryInput">
            <x-auth-header
                :title="__('Authentication code')"
                :description="__('Enter the 6-digit code from your authenticator app.')"
            />
        </div>

        <div x-show="showRecoveryInput" x-cloak>
            <x-auth-header
                :title="__('Recovery code')"
                :description="__('Enter one of your emergency recovery codes to regain access to your account.')"
            />
        </div>

        <form method="POST" action="{{ route('two-factor.login.store') }}" class="mt-6 flex flex-col gap-5">
            @csrf

            <div x-show="!showRecoveryInput">
                <div class="flex items-center justify-center py-1" x-ref="otp">
                    <flux:otp
                        x-model="code"
                        length="6"
                        name="code"
                        label="OTP Code"
                        label:sr-only
                        class="mx-auto"
                    />
                </div>
                @error('code')
                    <p class="cw-error text-center">{{ $message }}</p>
                @enderror
            </div>

            <div x-show="showRecoveryInput" x-cloak>
                <x-ui.input
                    type="text"
                    name="recovery_code"
                    x-ref="recovery_code"
                    x-bind:required="showRecoveryInput"
                    autocomplete="one-time-code"
                    x-model="recovery_code"
                    label="Recovery code"
                    placeholder="Enter a recovery code"
                />
            </div>

            <x-ui.button type="submit" class="w-full">
                {{ __('Continue') }}
            </x-ui.button>

            <p class="text-center text-sm text-ink-muted">
                <span>{{ __('or you can') }}</span>
                <button type="button" class="cw-link ml-1" x-on:click="toggleInput()">
                    <span x-show="!showRecoveryInput">{{ __('login using a recovery code') }}</span>
                    <span x-show="showRecoveryInput" x-cloak>{{ __('login using an authentication code') }}</span>
                </button>
            </p>
        </form>
    </div>
</x-layouts::auth>
