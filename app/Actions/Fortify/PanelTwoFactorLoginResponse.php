<?php

namespace App\Actions\Fortify;

use App\Models\User;
use App\Support\PanelMfaSession;
use Laravel\Fortify\Http\Responses\TwoFactorLoginResponse;

class PanelTwoFactorLoginResponse extends TwoFactorLoginResponse
{
    public function toResponse($request)
    {
        $user = $request->user(config()->string('fortify.guard'));

        if ($user instanceof User && $user->two_factor_confirmed_at !== null && filled($user->two_factor_secret)) {
            PanelMfaSession::record($request, $user);
        }

        return parent::toResponse($request);
    }
}
