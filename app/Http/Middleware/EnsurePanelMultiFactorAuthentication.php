<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\PanelMfaSession;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Laravel\Fortify\Features;
use Symfony\Component\HttpFoundation\Response;

class EnsurePanelMultiFactorAuthentication
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next, string ...$routeNames): Response
    {
        if ($routeNames !== [] && ! $request->routeIs(...$routeNames)) {
            return $next($request);
        }

        $user = $request->user();

        if (! $user instanceof User) {
            abort_if($request->expectsJson(), 401);

            return redirect()->guest(route('login'));
        }

        abort_unless($user->canAccessPanel(Filament::getPanel('admin')), 403);

        if (! config()->boolean('admin-panel.restrict_access')) {
            return $next($request);
        }

        if (! $user->hasVerifiedEmail()) {
            abort_if($request->expectsJson() || ! Features::enabled(Features::emailVerification()), 403);

            return redirect()->guest(route('verification.notice'));
        }

        abort_unless(Features::canManageTwoFactorAuthentication(), 403);

        if ($user->two_factor_confirmed_at === null || blank($user->two_factor_secret) || ! PanelMfaSession::isSatisfied($request, $user)) {
            return redirect()->route('profile.show')->with('panel-mfa-required', true);
        }

        return $next($request);
    }
}
