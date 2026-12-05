<?php

namespace App\Providers;

use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use SocialiteProviders\Manager\SocialiteWasCalled;
use SocialiteProviders\Microsoft\Provider as MicrosoftProvider;

class AppServiceProvider extends ServiceProvider
{
    public const int BOOKING_CREATE_PER_ADDRESS_PER_HOUR = 10;

    public const int BOOKING_CREATE_GLOBAL_PER_DAY = 50;

    public const int BOOKING_CREATE_PER_EMAIL_PER_DAY = 3;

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
        $this->configureDefaults();
        $this->configureBookingRateLimits();

        Event::listen(function (SocialiteWasCalled $event): void {
            $event->extendSocialite('microsoft', MicrosoftProvider::class);
        });
    }

    /**
     * Per address, because the booking pages are open to the world. Creating a
     * booking is also capped across all addresses and per guest email, so a
     * script on a handful of addresses cannot drain the roughly 300 open slots
     * or turn the confirmation mail into a sender to arbitrary inboxes.
     */
    protected function configureBookingRateLimits(): void
    {
        RateLimiter::for('booking-view', fn (Request $request) => Limit::perMinute(60)->by((string) $request->ip()));
        RateLimiter::for('booking-create', fn (Request $request) => $this->bookingCreateLimits($request));
        RateLimiter::for('booking-cancel', fn (Request $request) => Limit::perMinute(10)->by((string) $request->ip()));
    }

    /**
     * @return list<Limit>
     */
    protected function bookingCreateLimits(Request $request): array
    {
        $limits = [
            Limit::perHour(self::BOOKING_CREATE_PER_ADDRESS_PER_HOUR)->by('address:'.$request->ip()),
            Limit::perDay(self::BOOKING_CREATE_GLOBAL_PER_DAY)->by('global'),
        ];

        $email = $request->input('email');
        $email = is_string($email) ? Str::lower(trim($email)) : '';

        if ($email !== '') {
            $limits[] = Limit::perDay(self::BOOKING_CREATE_PER_EMAIL_PER_DAY)->by('email:'.$email);
        }

        return $limits;
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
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
