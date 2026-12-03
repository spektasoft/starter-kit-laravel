<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Laravel\Fortify\Fortify;
use Symfony\Component\HttpFoundation\Response;

class ValidateRegistrationUsername
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->routeIs('register.store') && config('fortify.lowercase_usernames')) {
            // Fortify lowercases the username before calling the registration action.
            $request->validate([Fortify::username() => ['sometimes', 'required', 'string']]);
        }

        return $next($request);
    }
}
