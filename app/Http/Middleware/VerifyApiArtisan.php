<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class VerifyApiArtisan
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request):Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $apiArtisan = boolval(config('api.artisan', false));
        $environmentAllowsArtisan = app()->environment('local', 'testing');

        if (! $apiArtisan || ! $environmentAllowsArtisan) {
            $message = __('api.artisan_disabled');

            return response()->json([
                'errors' => [$message],
            ], Response::HTTP_METHOD_NOT_ALLOWED);
        }

        return $next($request);
    }
}
