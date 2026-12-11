<?php

declare(strict_types=1);

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Laravel\Fortify\Fortify;

class FortifyServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Passwordless: sign-in is via SSO, an email login code, or a passkey.
        // Fortify's credential (password) login is disabled.
        Fortify::authenticateUsing(fn () => null);

        Fortify::loginView(fn (Request $request) => Inertia::render('auth/Login', [
            'status' => $request->session()->get('status'),
        ]));

        $this->configureRateLimiting();
    }

    /**
     * Configure rate limiting.
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('login', function (Request $request) {
            $throttleKey = Str::transliterate(Str::lower($request->string('email')->value()).'|'.$request->ip());

            return Limit::perMinute(5)->by($throttleKey);
        });

        RateLimiter::for('passkeys', function (Request $request) {
            $identifier = $request->string('credential.id')->value() ?: $request->session()->getId();

            return Limit::perMinute(10)->by($identifier.'|'.$request->ip());
        });

        RateLimiter::for('login-code', function (Request $request) {
            $email = Str::transliterate(Str::lower($request->string('email')->value()));

            return [
                Limit::perMinute(3)->by($email.'|'.$request->ip()),
                Limit::perHour(5)->by('email:'.$email),
            ];
        });

        RateLimiter::for('login-code-verify', function (Request $request) {
            $limits = [Limit::perMinute(10)->by($request->session()->getId().'|'.$request->ip())];
            $email = $request->session()->get('login-code-email');

            if (is_string($email)) {
                $limits[] = Limit::perHour(10)->by('email:'.$email);
            }

            return $limits;
        });
    }
}
