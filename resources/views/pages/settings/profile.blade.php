<?php

use App\Concerns\ProfileValidationRules;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Profile settings')] class extends Component {
    use ProfileValidationRules;

    public string $name = '';
    public string $email = '';

    /**
     * Mount the component.
     */
    public function mount(): void
    {
        $this->name = Auth::user()->name;
        $this->email = Auth::user()->email;
    }

    /**
     * Update the profile information for the currently authenticated user.
     */
    public function updateProfileInformation(): void
    {
        $user = Auth::user();

        if (config('fortify.lowercase_usernames')) {
            $this->email = Str::lower($this->email);
        }

        $validated = $this->validate($this->profileRules($user->id));

        $user->fill($validated);

        if ($user->isDirty('email')) {
            $user->email_verified_at = null;
        }

        $user->save();

        Flux::toast(variant: 'success', text: __('Profile updated.'));
    }

    /**
     * Send an email verification notification to the current user.
     */
    public function resendVerificationNotification(): void
    {
        $user = Auth::user();

        if ($user->hasVerifiedEmail()) {
            $this->redirectIntended(default: route('dashboard', absolute: false));

            return;
        }

        $user->sendEmailVerificationNotification();

        Session::flash('status', 'verification-link-sent');
    }

    #[Computed]
    public function hasUnverifiedEmail(): bool
    {
        return Auth::user() instanceof MustVerifyEmail && ! Auth::user()->hasVerifiedEmail();
    }

    #[Computed]
    public function showDeleteUser(): bool
    {
        return ! Auth::user() instanceof MustVerifyEmail
            || (Auth::user() instanceof MustVerifyEmail && Auth::user()->hasVerifiedEmail());
    }
}; ?>

<section class="w-full">
    @include('partials.settings-heading')

    <x-pages::settings.layout>
        <x-ui.card>
            <div class="mb-5">
                <h2 class="text-base font-semibold tracking-[-0.01em] text-ink">{{ __('Profile') }}</h2>
                <p class="mt-1 text-sm leading-6 text-ink-muted">{{ __('Update your name and email address.') }}</p>
            </div>

            <form wire:submit="updateProfileInformation" class="space-y-5">
                <x-ui.input wire:model="name" name="name" :label="__('Name')" type="text" required autofocus autocomplete="name" />
                <x-ui.input wire:model="email" name="email" :label="__('Email address')" type="email" required autocomplete="email" />

                @if ($this->hasUnverifiedEmail)
                    <x-ui.alert tone="warn" :title="__('Your email address is unverified.')">
                        <button type="button" wire:click.prevent="resendVerificationNotification" class="cw-link text-sm">
                            {{ __('Click here to re-send the verification email.') }}
                        </button>

                        @if (session('status') === 'verification-link-sent')
                            <span class="mt-1 block text-xs font-medium">
                                {{ __('A new verification link has been sent to your email address.') }}
                            </span>
                        @endif
                    </x-ui.alert>
                @endif

                <div class="flex items-center justify-end border-t border-line pt-5">
                    <x-ui.button type="submit" data-test="update-profile-button">
                        {{ __('Save') }}
                    </x-ui.button>
                </div>
            </form>
        </x-ui.card>

        @if ($this->showDeleteUser)
            <livewire:pages::settings.delete-user-form />
        @endif
    </x-pages::settings.layout>
</section>
