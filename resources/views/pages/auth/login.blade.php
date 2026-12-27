<x-layouts::auth :title="__('Log in')">
    <div class="flex flex-col gap-6">
        <x-auth-header :title="__('Log in to your account')" :description="__('Enter your email and password below to log in.')" />

        <x-auth-session-status :status="session('status')" />

        <x-passkey-verify />

        <form method="POST" action="{{ route('login.store') }}" class="flex flex-col gap-5">
            @csrf

            <x-ui.input
                name="email"
                :label="__('Email address')"
                :value="old('email')"
                type="email"
                required
                autofocus
                autocomplete="email"
                placeholder="you@example.com"
            />

            <x-ui.input
                name="password"
                :label="__('Password')"
                type="password"
                required
                autocomplete="current-password"
                :placeholder="__('Enter your password')"
                viewable
            />

            <div class="flex flex-wrap items-center justify-between gap-3">
                <x-ui.checkbox name="remember" :label="__('Remember me')" :checked="(bool) old('remember')" />

                @if (Route::has('password.request'))
                    <a href="{{ route('password.request') }}" wire:navigate class="cw-link text-[0.8125rem]">
                        {{ __('Forgot your password?') }}
                    </a>
                @endif
            </div>

            <x-ui.button type="submit" class="mt-1 w-full" data-test="login-button">
                {{ __('Log in') }}
            </x-ui.button>
        </form>

        <p class="border-t border-line pt-5 text-center text-sm text-ink-muted">
            {{ __('Don\'t have an account?') }}
            <a href="{{ route('register') }}" wire:navigate class="cw-link ml-1">{{ __('Sign up') }}</a>
        </p>
    </div>
</x-layouts::auth>
