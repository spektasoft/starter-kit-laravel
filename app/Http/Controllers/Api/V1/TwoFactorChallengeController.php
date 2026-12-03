<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\MfaLoginChallenge;
use App\Models\User;
use App\Services\MfaLoginChallengeService;
use App\Services\MfaLoginChallengeSigningConfigurationException;
use App\Services\MfaLoginChallengeTokenPersistenceException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\Events\RecoveryCodeReplaced;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\RecoveryCode;
use RuntimeException;
use Throwable;

class TwoFactorChallengeController
{
    public function __invoke(Request $request, MfaLoginChallengeService $challenges): JsonResponse
    {
        try {
            $request->validate([
                'login_id' => 'required|string',
                'device_name' => 'required|string',
                'code' => 'nullable|string',
                'recovery_code' => 'nullable|string',
            ]);

            /** @var string */
            $loginId = $request->login_id;
            /** @var string */
            $code = $request->code ?? '';
            /** @var string */
            $recoveryCode = $request->recovery_code ?? '';
            $deviceName = $request->input('device_name');
            if (! is_string($deviceName)) {
                throw ValidationException::withMessages([
                    'device_name' => ['The device name must be a string.'],
                ]);
            }
            $deviceName = strip_tags($deviceName);

            $candidate = $challenges->resolve($loginId);
            if (! $candidate) {
                return $this->invalidChallengeResponse();
            }

            $result = DB::connection((new User)->getConnectionName())->transaction(function () use ($candidate, $code, $recoveryCode, $deviceName) {
                $user = User::query()
                    ->whereKey($candidate->user_id)
                    ->lockForUpdate()
                    ->first();

                if (! $user || ! $user->two_factor_secret
                    || (Fortify::confirmsTwoFactorAuthentication() && ! $user->two_factor_confirmed_at)) {
                    return null;
                }

                $challenge = MfaLoginChallenge::query()
                    ->whereKey($candidate->getKey())
                    ->where('user_id', $user->getKey())
                    ->where('purpose', MfaLoginChallengeService::PURPOSE)
                    ->where('expires_at', $candidate->expires_at)
                    ->whereNull('consumed_at')
                    ->where('expires_at', '>', now())
                    ->lockForUpdate()
                    ->first();

                if (! $challenge) {
                    return null;
                }

                $replacementCode = null;
                if ($code !== '' && $this->hasValidCode($user, $code)) {
                    // Keep TOTP as the first accepted factor, matching the existing API contract.
                } elseif ($recoveryCode !== '' && ($replacementCode = $this->matchingRecoveryCode($user, $recoveryCode)) !== null) {
                    // Recovery codes are replaced only after the challenge is atomically consumed.
                } else {
                    throw ValidationException::withMessages([
                        'code' => ['The provided credentials are incorrect.'],
                        'recovery_code' => ['The provided credentials are incorrect.'],
                    ]);
                }

                $consumed = MfaLoginChallenge::query()
                    ->whereKey($challenge->getKey())
                    ->where('user_id', $user->getKey())
                    ->where('purpose', MfaLoginChallengeService::PURPOSE)
                    ->where('expires_at', $candidate->expires_at)
                    ->whereNull('consumed_at')
                    ->where('expires_at', '>', now())
                    ->update(['consumed_at' => now()]);

                if ($consumed !== 1) {
                    return null;
                }

                if ($replacementCode !== null) {
                    $this->replaceRecoveryCode($user, $replacementCode);
                }

                try {
                    $token = $user->createToken(
                        $deviceName,
                        ['read'],
                        now()->addMinutes(config()->integer('api.login_token_lifetime')),
                    )->plainTextToken;
                } catch (Throwable) {
                    throw new MfaLoginChallengeTokenPersistenceException;
                }

                return [
                    'token' => $token,
                    'user' => $user,
                    'replaced_code' => $replacementCode,
                ];
            });

            if ($result === null) {
                return $this->invalidChallengeResponse();
            }

            if ($result['replaced_code'] !== null) {
                try {
                    event(new RecoveryCodeReplaced($result['user'], $result['replaced_code']));
                } catch (Throwable) {
                    // The token and recovery-code update have committed; listener failures must not undo login.
                    Log::error('API MFA recovery-code event dispatch failed.', [
                        'operation' => 'complete',
                        'category' => 'recovery_code_event',
                    ]);
                }
            }

            return response()->json([
                'token' => $result['token'],
            ]);
        } catch (ValidationException $e) {
            return response()->json([
                'errors' => $e->errors(),
            ], JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        } catch (Throwable $exception) {
            $category = match (true) {
                $exception instanceof MfaLoginChallengeSigningConfigurationException => 'signing_configuration',
                $exception instanceof MfaLoginChallengeTokenPersistenceException => 'token_persistence',
                default => 'challenge_completion',
            };

            Log::error('API MFA challenge completion failed.', [
                'operation' => 'complete',
                'category' => $category,
            ]);

            return response()->json([
                'errors' => ['An unexpected error occurred.'],
            ], JsonResponse::HTTP_INTERNAL_SERVER_ERROR);
        }
    }

    private function invalidChallengeResponse(): JsonResponse
    {
        return response()->json([
            'errors' => ['The login challenge is invalid or expired.'],
        ], JsonResponse::HTTP_UNAUTHORIZED);
    }

    private function hasValidCode(User $user, string $code): bool
    {
        if (! $user->two_factor_secret) {
            return false;
        }

        try {
            /** @var string */
            $secret = decrypt($user->two_factor_secret);

            return app(TwoFactorAuthenticationProvider::class)->verify($secret, $code);
        } catch (DecryptException) {
            return false;
        }
    }

    private function matchingRecoveryCode(User $user, string $recoveryCode): ?string
    {
        /** @var string[] $recoveryCodes */
        $recoveryCodes = $user->recoveryCodes();

        foreach ($recoveryCodes as $code) {
            if (hash_equals($code, $recoveryCode)) {
                return $code;
            }
        }

        return null;
    }

    private function replaceRecoveryCode(User $user, string $code): void
    {
        /** @var string[] $recoveryCodes */
        $recoveryCodes = $user->recoveryCodes();
        $replacementCode = RecoveryCode::generate();
        $replaced = false;

        foreach ($recoveryCodes as $index => $recoveryCode) {
            if (hash_equals($recoveryCode, $code)) {
                $recoveryCodes[$index] = $replacementCode;
                $replaced = true;
                break;
            }
        }

        if (! $replaced) {
            throw new RuntimeException('The recovery code changed during challenge completion.');
        }

        $user->forceFill([
            'two_factor_recovery_codes' => Fortify::currentEncrypter()->encrypt(json_encode($recoveryCodes, JSON_THROW_ON_ERROR)),
        ])->save();
    }
}
