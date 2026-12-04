<?php

namespace App\Support;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Log;
use Throwable;

class SecurityEvent
{
    public static function actorId(): ?string
    {
        try {
            $guard = auth()->guard();

            return $guard->hasUser() ? self::identifier($guard->id()) : null;
        } catch (Throwable) {
            return null;
        }
    }

    public static function identifier(mixed $value): ?string
    {
        return is_string($value) || is_int($value) ? (string) $value : null;
    }

    public static function record(string $action, string $outcome, ?string $actorId = null, ?string $targetType = null, ?string $targetId = null, ?string $relatedId = null, ?Connection $connection = null): void
    {
        $timestamp = now()->utc()->toIso8601String();
        $write = static function () use ($action, $outcome, $actorId, $targetType, $targetId, $relatedId, $timestamp): void {
            try {
                Log::info('security.event', [
                    'action' => $action,
                    'outcome' => $outcome,
                    'actor_id' => $actorId,
                    'target_type' => $targetType,
                    'target_id' => $targetId,
                    'related_id' => $relatedId,
                    'timestamp' => $timestamp,
                ]);
            } catch (Throwable) {
                // Security logging must not change the outcome of the protected operation.
            }
        };

        try {
            if ($connection !== null && $outcome === 'success' && $connection->transactionLevel() > 0) {
                $connection->afterCommit($write);

                return;
            }

            $write();
        } catch (Throwable) {
            // Logging failures must not change authentication or account operations.
        }
    }
}
