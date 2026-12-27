<?php

namespace App\Providers;

use App\Contracts\AddressResolver;
use App\Contracts\Clock;
use App\Contracts\TlsHandshaker;
use App\Services\Network\DnsAddressResolver;
use App\Services\Operations\ConfigValidator;
use App\Services\Tls\OpenSslTlsHandshaker;
use App\Support\SystemClock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(Clock::class, SystemClock::class);
        $this->app->singleton(AddressResolver::class, DnsAddressResolver::class);
        $this->app->singleton(TlsHandshaker::class, OpenSslTlsHandshaker::class);
        $this->app->singleton(ConfigValidator::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        // Fail clearly at boot when critical policy configuration is invalid.
        // Tests that intentionally boot with invalid config call ConfigValidator directly.
        if (! $this->app->runningUnitTests()) {
            $this->app->make(ConfigValidator::class)->assertValid();
        }

        DB::prohibitDestructiveCommands(
            $this->app->isProduction(),
        );

        Password::defaults(fn (): ?Password => $this->app->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
