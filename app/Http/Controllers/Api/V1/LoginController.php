<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\User;
use App\Services\MfaLoginChallengeService;
use App\Services\MfaLoginChallengeSigningConfigurationException;
use App\Support\SecurityEvent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Throwable;

class LoginController
{
    public function __invoke(Request $request): JsonResponse
    {
        $user = null;

        try {
            $request->validate([
                Fortify::username() => 'required',
                'password' => 'required',
                'device_name' => 'required',
            ]);

            /** @var string */
            $username = $request->{Fortify::username()};
            /** @var string */
            $password = $request->password;
            /** @var string */
            $device_name = $request->device_name;
            $device_name = strip_tags($device_name);

            if (config('fortify.lowercase_usernames')) {
                $username = Str::lower($username);
            }

            $user = User::where(Fortify::username(), $username)->first();

            if (! $user || ! Hash::check($password, $user->password)) {
                throw ValidationException::withMessages([
                    Fortify::username() => ['The provided credentials are incorrect.'],
                ]);
            }

            // Check if a two-factor challenge is required
            $usesTwoFactorAuthenticatable = in_array(TwoFactorAuthenticatable::class, class_uses_recursive($user));
            $hasTwoFactorSecret = ! is_null($user->two_factor_secret);
            $isTwoFactorConfirmed = ! is_null($user->two_factor_confirmed_at);
            $requiresConfirmation = Fortify::confirmsTwoFactorAuthentication();

            if ($usesTwoFactorAuthenticatable && $hasTwoFactorSecret && (! $requiresConfirmation || $isTwoFactorConfirmed)) {
                // Trigger challenge if:
                // - User uses the 2FA trait
                // - User has enabled 2FA (secret exists)
                // - AND (Fortify doesn't require confirmation OR the user has confirmed)
                $response = $this->twoFactorChallengeResponse($user);
                SecurityEvent::record('mfa.challenge.issue', 'success', null, 'user', $user->id);

                return $response;
            }

            // If no 2FA challenge is required, create and return the token
            $token = $user->createToken(
                $device_name,
                ['read'],
                now()->addMinutes(config()->integer('api.login_token_lifetime')),
            );

            SecurityEvent::record('token.create', 'success', $user->id, 'token', SecurityEvent::identifier($token->accessToken->getKey()), $user->id, $token->accessToken->getConnection());
            SecurityEvent::record('authentication.api', 'success', $user->id, 'user', $user->id, connection: $user->getConnection());

            return response()->json([
                'token' => $token->plainTextToken,
            ]);
        } catch (ValidationException $e) {
            SecurityEvent::record('authentication.api', 'failure', null, $user ? 'user' : null, $user?->id);

            return response()->json([
                'errors' => $e->errors(),
            ], 422);
        } catch (Throwable) {
            SecurityEvent::record('authentication.api', 'failure', null, $user ? 'user' : null, $user?->id);

            return response()->json([
                'errors' => ['An unexpected error occurred.'],
            ], 500);
        }
    }

    private function twoFactorChallengeResponse(User $user): JsonResponse
    {
        try {
            $loginId = app(MfaLoginChallengeService::class)->issue($user);
        } catch (Throwable $exception) {
            Log::error('API MFA challenge issuance failed.', [
                'operation' => 'issue',
                'category' => $exception instanceof MfaLoginChallengeSigningConfigurationException
                    ? 'signing_configuration'
                    : 'challenge_issuance',
            ]);

            throw $exception;
        }

        return response()->json([
            'login_id' => $loginId,
            'two_factor' => true,
        ]);
    }
}
