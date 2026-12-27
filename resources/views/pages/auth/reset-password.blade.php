<x-layouts::auth :title="__('Reset password')">
    <div class="flex flex-col gap-6">
        <x-auth-header :title="__('Reset password')" :description="__('Choose a new password for your account.')" />

        <x-auth-session-status :status="session('status')" />

        <form method="POST" action="{{ route('password.update') }}" class="flex flex-col gap-5">
            @csrf

            <input type="hidden" name="token" value="{{ request()->route('token') }}">

            <x-ui.input
                name="email"
                :value="old('email', request('email'))"
                :label="__('Email address')"
                type="email"
                required
                autocomplete="email"
            />

            <x-ui.input
                name="password"
                :label="__('New password')"
                type="password"
                required
                autofocus
                autocomplete="new-password"
                :placeholder="__('Enter a new password')"
                passwordrules="{{ \Illuminate\Validation\Rules\Password::defaults()->toPasswordRulesString() }}"
                viewable
            />

            <x-ui.input
                name="password_confirmation"
                :label="__('Confirm password')"
                type="password"
                required
                autocomplete="new-password"
                :placeholder="__('Repeat your new password')"
                passwordrules="{{ \Illuminate\Validation\Rules\Password::defaults()->toPasswordRulesString() }}"
                viewable
            />

            <x-ui.button type="submit" class="mt-1 w-full" data-test="reset-password-button">
                {{ __('Reset password') }}
            </x-ui.button>
        </form>
    </div>
</x-layouts::auth>
