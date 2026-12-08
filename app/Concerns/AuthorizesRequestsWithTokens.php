<?php

namespace App\Concerns;

use App\Models\User;
use App\Support\SecurityEvent;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\TransientToken;

trait AuthorizesRequestsWithTokens
{
    /**
     * Authorize the current user's token ability and policy permission.
     *
     * First-party sessions use policy authorization only. Persisted bearer tokens
     * must have both the requested ability and the policy permission.
     *
     * @throws AuthorizationException If the credential or policy denies access.
     */
    protected function authorizeTokenAndPolicy(string $tokenPermission, string $policyAbility, mixed $policyArguments = []): void
    {
        $user = Auth::guard('sanctum')->user();

        if (! $user instanceof User) {
            throw new AuthorizationException;
        }

        try {
            $this->authorizeCredential($user->currentAccessToken(), $tokenPermission);
        } catch (AuthorizationException $exception) {
            SecurityEvent::record('access.token.'.$policyAbility, 'denied', $user->id, 'user',
                $policyArguments instanceof User ? $policyArguments->id : null);

            throw $exception;
        }

        Gate::forUser($user)->authorize($policyAbility, $policyArguments);
    }

    /**
     * Authorize a first-party session credential or a persisted bearer token.
     *
     * @throws AuthorizationException If the credential is absent, unknown, or lacks the ability.
     */
    private function authorizeCredential(mixed $token, string $tokenPermission): void
    {
        if ($token instanceof TransientToken) {
            // First-party sessions are authorized by their policy alone.
            return;
        }

        if ($token instanceof PersonalAccessToken) {
            if (! $token->can($tokenPermission)) {
                throw new AuthorizationException;
            }

            return;
        }

        throw new AuthorizationException;
    }
}
