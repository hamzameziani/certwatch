<?php

use App\Concerns\PasswordValidationRules;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;
use Livewire\Attributes\Title;
use Livewire\Component;
use Laravel\Passkeys\Actions\DeletePasskey;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;

new #[Title('Security settings')] class extends Component {
    use PasswordValidationRules;

    public string $current_password = '';
    public string $password = '';
    public string $password_confirmation = '';

    public bool $canManageTwoFactor;

    public bool $twoFactorEnabled;

    public bool $requiresConfirmation;

    #[Locked]
    public bool $canManagePasskeys;

    #[Locked]
    public array $passkeys = [];

    public bool $showDeleteModal = false;

    #[Locked]
    public ?int $deletingPasskeyId = null;

    #[Locked]
    public string $deletingPasskeyName = '';

    /**
     * Mount the component.
     */
    public function mount(DisableTwoFactorAuthentication $disableTwoFactorAuthentication): void
    {
        $this->canManageTwoFactor = Features::canManageTwoFactorAuthentication();

        if ($this->canManageTwoFactor) {
            if (Fortify::confirmsTwoFactorAuthentication() && is_null(auth()->user()->two_factor_confirmed_at)) {
                $disableTwoFactorAuthentication(auth()->user());
            }

            $this->twoFactorEnabled = auth()->user()->hasEnabledTwoFactorAuthentication();
            $this->requiresConfirmation = Features::optionEnabled(Features::twoFactorAuthentication(), 'confirm');
        }

        $this->canManagePasskeys = Features::canManagePasskeys();

        if ($this->canManagePasskeys) {
            $this->loadPasskeys();
        }
    }

    /**
     * Update the password for the currently authenticated user.
     */
    public function updatePassword(): void
    {
        try {
            $validated = $this->validate([
                'current_password' => $this->currentPasswordRules(),
                'password' => $this->passwordRules(),
            ]);
        } catch (ValidationException $e) {
            $this->reset('current_password', 'password', 'password_confirmation');

            throw $e;
        }

        Auth::user()->update([
            'password' => $validated['password'],
        ]);

        $this->reset('current_password', 'password', 'password_confirmation');

        Flux::toast(variant: 'success', text: __('Password updated.'));
    }

    /**
     * Load the user's passkeys.
     */
    public function loadPasskeys(): void
    {
        $this->passkeys = auth()->user()->passkeys()
            ->select(['id', 'name', 'credential', 'created_at', 'last_used_at'])
            ->latest()
            ->get()
            ->map(fn ($passkey) => [
                'id' => $passkey->id,
                'name' => $passkey->name,
                'authenticator' => $passkey->authenticator,
                'created_at_diff' => $passkey->created_at->diffForHumans(),
                'last_used_at_diff' => $passkey->last_used_at?->diffForHumans(),
            ])
            ->toArray();
    }

    /**
     * Show the delete confirmation modal.
     */
    public function confirmDelete(int $passkeyId): void
    {
        $passkey = auth()->user()->passkeys()->findOrFail($passkeyId);

        $this->deletingPasskeyId = $passkey->id;
        $this->deletingPasskeyName = $passkey->name;
        $this->showDeleteModal = true;
    }

    /**
     * Delete the passkey.
     */
    public function deletePasskey(DeletePasskey $deletePasskey): void
    {
        if (! $this->deletingPasskeyId) {
            return;
        }

        $passkey = auth()->user()->passkeys()->findOrFail($this->deletingPasskeyId);

        $deletePasskey(auth()->user(), $passkey);

        $this->closeDeleteModal();
        $this->loadPasskeys();
    }

    /**
     * Close the delete confirmation modal.
     */
    public function closeDeleteModal(): void
    {
        $this->showDeleteModal = false;
        $this->deletingPasskeyId = null;
        $this->deletingPasskeyName = '';
    }

    /**
     * Handle the two-factor authentication enabled event.
     */
    #[On('two-factor-enabled')]
    public function onTwoFactorEnabled(): void
    {
        $this->twoFactorEnabled = true;
    }

    /**
     * Disable two-factor authentication for the user.
     */
    public function disable(DisableTwoFactorAuthentication $disableTwoFactorAuthentication): void
    {
        $disableTwoFactorAuthentication(auth()->user());

        $this->twoFactorEnabled = false;
    }
}; ?>

<section class="w-full">
    @include('partials.settings-heading')

    <x-pages::settings.layout>
        <x-ui.card>
            <div class="mb-5">
                <h2 class="text-base font-semibold tracking-[-0.01em] text-ink">{{ __('Update password') }}</h2>
                <p class="mt-1 text-sm leading-6 text-ink-muted">{{ __('Ensure your account is using a long, random password to stay secure.') }}</p>
            </div>

            <form method="POST" wire:submit="updatePassword" class="space-y-5">
                <x-ui.input
                    wire:model="current_password"
                    name="current_password"
                    :label="__('Current password')"
                    type="password"
                    required
                    autocomplete="current-password"
                    viewable
                />
                <x-ui.input
                    wire:model="password"
                    name="password"
                    :label="__('New password')"
                    type="password"
                    required
                    autocomplete="new-password"
                    passwordrules="{{ \Illuminate\Validation\Rules\Password::defaults()->toPasswordRulesString() }}"
                    viewable
                />
                <x-ui.input
                    wire:model="password_confirmation"
                    name="password_confirmation"
                    :label="__('Confirm password')"
                    type="password"
                    required
                    autocomplete="new-password"
                    passwordrules="{{ \Illuminate\Validation\Rules\Password::defaults()->toPasswordRulesString() }}"
                    viewable
                />

                <div class="flex items-center justify-end border-t border-line pt-5">
                    <x-ui.button type="submit" data-test="update-password-button">
                        {{ __('Save') }}
                    </x-ui.button>
                </div>
            </form>
        </x-ui.card>

        @if ($canManageTwoFactor)
            <x-ui.card>
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h2 class="text-base font-semibold tracking-[-0.01em] text-ink">{{ __('Two-factor authentication') }}</h2>
                        <p class="mt-1 text-sm leading-6 text-ink-muted">{{ __('Manage your two-factor authentication settings') }}</p>
                    </div>

                    @if ($twoFactorEnabled)
                        <span class="inline-flex items-center gap-1.5 rounded-full border border-ok-line bg-ok-soft px-2.5 py-0.5 text-xs font-semibold text-ok">
                            <x-ui.icon name="check" class="h-3.5 w-3.5" />
                            {{ __('Enabled') }}
                        </span>
                    @else
                        <span class="inline-flex items-center gap-1.5 rounded-full border border-line bg-subtle px-2.5 py-0.5 text-xs font-semibold text-ink-soft">
                            <span class="h-1.5 w-1.5 shrink-0 rounded-full bg-ink-muted" aria-hidden="true"></span>
                            {{ __('Not enabled') }}
                        </span>
                    @endif
                </div>

                <div class="mt-5 border-t border-line pt-5" wire:cloak>
                    @if ($twoFactorEnabled)
                        <div class="space-y-4">
                            <p class="text-sm leading-6 text-ink-soft">
                                {{ __('You will be prompted for a secure, random pin during login, which you can retrieve from the TOTP-supported application on your phone.') }}
                            </p>

                            <x-ui.button variant="danger-ghost" wire:click="disable">
                                {{ __('Disable 2FA') }}
                            </x-ui.button>

                            <livewire:pages::settings.two-factor.recovery-codes :$requiresConfirmation />
                        </div>
                    @else
                        <div class="space-y-4">
                            <p class="text-sm leading-6 text-ink-soft">
                                {{ __('When you enable two-factor authentication, you will be prompted for a secure pin during login. This pin can be retrieved from a TOTP-supported application on your phone.') }}
                            </p>

                            <flux:modal.trigger name="two-factor-setup-modal">
                                <x-ui.button wire:click="$dispatch('start-two-factor-setup')">
                                    {{ __('Enable 2FA') }}
                                </x-ui.button>
                            </flux:modal.trigger>

                            <livewire:pages::settings.two-factor-setup-modal :requires-confirmation="$requiresConfirmation" />
                        </div>
                    @endif
                </div>
            </x-ui.card>
        @endif

        @if ($canManagePasskeys)
            <x-ui.card>
                <div>
                    <h2 class="text-base font-semibold tracking-[-0.01em] text-ink">{{ __('Passkeys') }}</h2>
                    <p class="mt-1 text-sm leading-6 text-ink-muted">{{ __('Manage your passkeys for passwordless sign-in') }}</p>
                </div>

                <div class="mt-5 border-t border-line pt-5" wire:cloak>
                    <div class="divide-y divide-line overflow-hidden rounded-xl border border-line">
                        @forelse ($passkeys as $passkey)
                            <div class="flex items-center justify-between gap-3 px-4 py-3.5">
                                <div class="flex min-w-0 items-center gap-3">
                                    <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xl border border-line bg-subtle text-ink-soft" aria-hidden="true">
                                        <x-ui.icon name="key" class="h-4 w-4" />
                                    </span>
                                    <div class="min-w-0">
                                        <div class="flex flex-wrap items-center gap-2">
                                            <p class="truncate text-sm font-semibold text-ink">{{ $passkey['name'] }}</p>
                                            @if ($passkey['authenticator'])
                                                <span class="rounded-full border border-line bg-subtle px-2 py-0.5 text-[0.6875rem] font-semibold text-ink-soft">{{ $passkey['authenticator'] }}</span>
                                            @endif
                                        </div>
                                        <p class="mt-0.5 text-xs text-ink-muted">
                                            {{ __('Added :time', ['time' => $passkey['created_at_diff']]) }}
                                            @if ($passkey['last_used_at_diff'])
                                                <span class="mx-1 opacity-60" aria-hidden="true">&middot;</span>
                                                {{ __('Last used :time', ['time' => $passkey['last_used_at_diff']]) }}
                                            @endif
                                        </p>
                                    </div>
                                </div>

                                <button
                                    type="button"
                                    wire:click="confirmDelete({{ $passkey['id'] }})"
                                    class="inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-lg text-ink-muted transition-colors hover:bg-danger-soft hover:text-danger-strong focus-visible:outline-offset-2"
                                    aria-label="{{ __('Remove passkey :name', ['name' => $passkey['name']]) }}"
                                    title="{{ __('Remove passkey') }}"
                                >
                                    <x-ui.icon name="trash" class="h-4 w-4" />
                                </button>
                            </div>
                        @empty
                            <div class="flex flex-col items-center px-4 py-9 text-center">
                                <span class="flex h-11 w-11 items-center justify-center rounded-2xl border border-line bg-subtle text-ink-muted" aria-hidden="true">
                                    <x-ui.icon name="key" class="h-5 w-5" />
                                </span>
                                <p class="mt-3 text-sm font-semibold text-ink">{{ __('No passkeys yet') }}</p>
                                <p class="mt-1 text-sm text-ink-muted">{{ __('Add a passkey to sign in without a password') }}</p>
                            </div>
                        @endforelse
                    </div>

                    <div class="mt-4">
                        <x-passkey-registration />
                    </div>
                </div>
            </x-ui.card>
        @endif
    </x-pages::settings.layout>

    <flux:modal
        name="delete-passkey-modal"
        class="max-w-md md:min-w-md"
        @close="closeDeleteModal"
        wire:model="showDeleteModal"
    >
        <div class="space-y-5">
            <div class="space-y-1.5">
                <h2 class="text-lg font-semibold tracking-[-0.02em] text-ink">{{ __('Remove passkey') }}</h2>
                <p class="text-sm leading-6 text-ink-muted">
                    {{ __('Are you sure you want to remove the passkey ":name"? You will no longer be able to use it to sign in.', ['name' => $deletingPasskeyName]) }}
                </p>
            </div>

            <div class="flex justify-end gap-2.5 border-t border-line pt-5">
                <x-ui.button variant="secondary" type="button" wire:click="closeDeleteModal">
                    {{ __('Cancel') }}
                </x-ui.button>
                <x-ui.button variant="danger" type="button" wire:click="deletePasskey">
                    {{ __('Remove passkey') }}
                </x-ui.button>
            </div>
        </div>
    </flux:modal>
</section>
