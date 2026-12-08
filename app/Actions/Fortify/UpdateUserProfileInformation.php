<?php

namespace App\Actions\Fortify;

use App\Models\User;
use App\Support\AccountInput;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Laravel\Fortify\Contracts\UpdatesUserProfileInformation;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;
use Laravel\Jetstream\Jetstream;

class UpdateUserProfileInformation implements UpdatesUserProfileInformation
{
    /**
     * Validate and update the given user's profile information.
     *
     * @param  array<string, string>  $input
     */
    public function update(User $user, array $input): void
    {
        $usernameField = Fortify::username();

        // Normalize input according to configuration
        if (config('fortify.lowercase_usernames') && is_string($input[$usernameField] ?? null)) {
            $input[$usernameField] = Str::lower($input[$usernameField]);
        }

        Validator::make($input, [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', ...AccountInput::EMAIL_RULES, Rule::unique('users')->ignore($user)],
        ])->validateWithBag('updateProfileInformation');

        if (Jetstream::managesProfilePhotos()) {
            $user->profilePhotoMedia()->associate($input['profile_photo_media_id'] ?? null);
        }

        if ($input['email'] !== $user->email) {
            $this->updateVerifiedUser($user, $input);
        } else {
            $user->forceFill([
                'name' => $input['name'],
                'email' => $input['email'],
                $usernameField => $input[$usernameField], // Ensure normalized username is saved
            ])->save();
        }
    }

    /**
     * Update the given verified user's profile information.
     *
     * @param  array<string, string>  $input
     */
    protected function updateVerifiedUser(User $user, array $input): void
    {
        $usernameField = Fortify::username();

        $user->forceFill([
            'name' => $input['name'],
            'email' => $input['email'],
            $usernameField => $input[$usernameField],
        ])->save();

        if (Features::enabled(Features::emailVerification())) {
            $user->sendEmailVerificationNotification();
        }
    }
}
