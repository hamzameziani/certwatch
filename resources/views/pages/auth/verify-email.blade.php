<x-layouts::auth :title="__('Email verification')">
    <div class="flex flex-col gap-6">
        <div class="flex flex-col items-start gap-4">
            <span class="flex h-11 w-11 items-center justify-center rounded-xl border border-brand-line/60 bg-brand-soft text-brand" aria-hidden="true">
                <x-ui.icon name="mail" class="h-5 w-5" />
            </span>
            <x-auth-header
                :title="__('Verify your email address')"
                :description="__('Please verify your email address by clicking on the link we just emailed to you.')"
            />
        </div>

        @if (session('status') == 'verification-link-sent')
            <x-ui.alert tone="success">
                {{ __('A new verification link has been sent to the email address you provided during registration.') }}
            </x-ui.alert>
        @endif

        <div class="flex flex-col gap-3">
            <form method="POST" action="{{ route('verification.send') }}">
                @csrf
                <x-ui.button type="submit" class="w-full">
                    {{ __('Resend verification email') }}
                </x-ui.button>
            </form>

            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <x-ui.button variant="ghost" type="submit" class="w-full" data-test="logout-button">
                    {{ __('Log out') }}
                </x-ui.button>
            </form>
        </div>
    </div>
</x-layouts::auth>
