<?php

use App\Concerns\PasswordValidationRules;
use App\Livewire\Actions\Logout;
use Illuminate\Support\Facades\Auth;
use Livewire\Component;

new class extends Component {
    use PasswordValidationRules;

    public string $password = '';

    /**
     * Delete the currently authenticated user.
     */
    public function deleteUser(Logout $logout): void
    {
        $this->validate([
            'password' => $this->currentPasswordRules(),
        ]);

        tap(Auth::user(), $logout(...))->delete();

        $this->redirect('/', navigate: true);
    }
}; ?>

<flux:modal name="confirm-user-deletion" :show="$errors->isNotEmpty()" focusable class="max-w-lg">
    <form method="POST" wire:submit="deleteUser" class="space-y-5">
        <div class="space-y-1.5">
            <h2 class="text-lg font-semibold tracking-[-0.02em] text-ink">{{ __('Are you sure you want to delete your account?') }}</h2>
            <p class="text-sm leading-6 text-ink-muted">
                {{ __('Once your account is deleted, all of its resources and data will be permanently deleted. Please enter your password to confirm you would like to permanently delete your account.') }}
            </p>
        </div>

        <x-ui.input wire:model="password" name="password" :label="__('Password')" type="password" viewable />

        <div class="flex justify-end gap-2.5 border-t border-line pt-5">
            <flux:modal.close>
                <x-ui.button variant="secondary" type="button">{{ __('Cancel') }}</x-ui.button>
            </flux:modal.close>

            <x-ui.button variant="danger" type="submit" data-test="confirm-delete-user-button">
                {{ __('Delete account') }}
            </x-ui.button>
        </div>
    </form>
</flux:modal>
