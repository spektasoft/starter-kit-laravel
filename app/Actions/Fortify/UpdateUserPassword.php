<?php

namespace App\Actions\Fortify;

use App\Concerns\CanRestoreSession;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Laravel\Fortify\Contracts\UpdatesUserPasswords;

class UpdateUserPassword implements UpdatesUserPasswords
{
    use CanRestoreSession;
    use PasswordValidationRules;

    /**
     * Validate and update the user's password.
     *
     * @param  array<string, string>  $input
     */
    public function update(User $user, array $input): void
    {
        Validator::make($input, [
            'current_password' => ['required', 'string', 'current_password:web'],
            'password' => $this->passwordRules(),
        ], [
            'current_password.current_password' => __('The provided password does not match your current password.'),
        ])->validateWithBag('updatePassword');

        $request = request();
        $session = $request->hasSession() ? $request->session() : null;

        $user->forceFill([
            'password' => Hash::make($input['password']),
        ])->saveWithPasswordRevocation($session?->getId());

        if ($session !== null) {
            $session->regenerate(true);
            $this->restoreSession();
        }
    }
}
