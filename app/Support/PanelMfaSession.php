<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\Request;

class PanelMfaSession
{
    private const KEY = 'auth.panel_mfa';

    public static function record(Request $request, User $user): void
    {
        $request->session()->put(self::KEY, self::proof($request, $user));
    }

    public static function isSatisfied(Request $request, User $user): bool
    {
        return $request->session()->get(self::KEY) === self::proof($request, $user);
    }

    private static function proof(Request $request, User $user): string
    {
        return hash('sha256', implode('|', [
            $request->session()->getId(),
            $user->id,
            $user->two_factor_secret,
        ]));
    }
}
