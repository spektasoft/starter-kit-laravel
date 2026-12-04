<?php

namespace App\Providers;

use App\Actions\Fortify\CreateNewUser;
use App\Actions\Fortify\PanelTwoFactorLoginResponse;
use App\Actions\Fortify\ResetUserPassword;
use App\Actions\Fortify\UpdateUserPassword;
use App\Actions\Fortify\UpdateUserProfileInformation;
use App\Models\User;
use App\Support\SecurityEvent;
use Illuminate\Auth\Events\CurrentDeviceLogout;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\TwoFactorLoginResponse;
use Laravel\Fortify\Events\RecoveryCodesGenerated;
use Laravel\Fortify\Events\TwoFactorAuthenticationChallenged;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;
use Laravel\Fortify\Events\TwoFactorAuthenticationEnabled;
use Laravel\Fortify\Events\TwoFactorAuthenticationFailed;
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
        Event::listen(Login::class, static function (Login $event): void {
            if ($event->guard === config('fortify.guard') && $event->user instanceof User) {
                SecurityEvent::record('authentication.session', 'success', $event->user->id, 'user', $event->user->id);
            }
        });
        Event::listen(Failed::class, static function (Failed $event): void {
            if ($event->guard === config('fortify.guard')) {
                $user = $event->user instanceof User ? $event->user : null;
                SecurityEvent::record('authentication.session', 'failure', null, $user ? 'user' : null, $user?->id);
            }
        });
        Event::listen([Logout::class, CurrentDeviceLogout::class], static function (Logout|CurrentDeviceLogout $event): void {
            if ($event->guard === config('fortify.guard') && $event->user instanceof User) {
                SecurityEvent::record('authentication.session.logout', 'success', $event->user->id, 'user', $event->user->id);
            }
        });
        Event::listen(TwoFactorAuthenticationChallenged::class, static function (TwoFactorAuthenticationChallenged $event): void {
            SecurityEvent::record('mfa.challenge.issue', 'success', null, 'user', $event->user->id);
        });
        Event::listen(TwoFactorAuthenticationFailed::class, static function (TwoFactorAuthenticationFailed $event): void {
            SecurityEvent::record('mfa.challenge.complete', 'failure', null, 'user', $event->user->id);
        });
        Event::listen(TwoFactorAuthenticationEnabled::class, static function (TwoFactorAuthenticationEnabled $event): void {
            SecurityEvent::record('mfa.enrollment.start', 'success', SecurityEvent::actorId(), 'user', $event->user->id, connection: $event->user->getConnection());
        });
        Event::listen(TwoFactorAuthenticationConfirmed::class, static function (TwoFactorAuthenticationConfirmed $event): void {
            SecurityEvent::record('mfa.enrollment.confirm', 'success', SecurityEvent::actorId(), 'user', $event->user->id, connection: $event->user->getConnection());
        });
        Event::listen(TwoFactorAuthenticationDisabled::class, static function (TwoFactorAuthenticationDisabled $event): void {
            SecurityEvent::record('mfa.remove', 'success', SecurityEvent::actorId(), 'user', $event->user->id, connection: $event->user->getConnection());
        });
        Event::listen(RecoveryCodesGenerated::class, static function (RecoveryCodesGenerated $event): void {
            SecurityEvent::record('mfa.recovery_codes.regenerate', 'success', SecurityEvent::actorId(), 'user', $event->user->id, connection: $event->user->getConnection());
        });

        $this->app->singleton(TwoFactorLoginResponse::class, PanelTwoFactorLoginResponse::class);

        Fortify::createUsersUsing(CreateNewUser::class);
        Fortify::updateUserProfileInformationUsing(UpdateUserProfileInformation::class);
        Fortify::updateUserPasswordsUsing(UpdateUserPassword::class);
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);

        RateLimiter::for('login', function (Request $request) {
            /** @var string */
            $username = $request->input(Fortify::username());
            $throttleKey = Str::transliterate(Str::lower($username).'|'.$request->ip());

            return Limit::perMinute(5)->by($throttleKey);
        });

        RateLimiter::for('two-factor', function (Request $request) {
            return Limit::perMinute(5)->by($request->session()->get('login.id'));
        });
    }
}
