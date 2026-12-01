<?php

namespace App\Http\Controllers\Api\V1;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Throwable;

class ArtisanController
{
    public function keyGenerate(): JsonResponse
    {
        return $this->callArtisanCommand('key:generate');
    }

    public function migrate(): JsonResponse
    {
        return $this->callArtisanCommand('migrate --force');
    }

    public function optimize(): JsonResponse
    {
        return $this->callArtisanCommand('optimize');
    }

    public function seedPermissions(): JsonResponse
    {
        return $this->callArtisanCommand('seed:permissions');
    }

    public function storageLink(): JsonResponse
    {
        return $this->callArtisanCommand('storage:link');
    }

    private function callArtisanCommand(string $command): JsonResponse
    {
        Log::warning('Artisan command initiated via API.', [
            'command' => $command,
            'outcome' => 'started',
        ]);

        try {
            $exitCode = Artisan::call($command);

            if ($exitCode !== 0) {
                Log::error('Artisan command failed via API.', [
                    'command' => $command,
                    'outcome' => 'failure',
                    'exit_code' => $exitCode,
                ]);

                return response()->json([
                    'status' => 'error',
                    'command' => $command,
                    'message' => 'The command failed.',
                ], 500);
            }

            $auditContext = [
                'command' => $command,
                'outcome' => 'success',
                'exit_code' => $exitCode,
            ];

            if (in_array($command, ['key:generate', 'migrate --force'], true)) {
                Log::critical('Artisan command completed via API.', $auditContext);
            } else {
                Log::info('Artisan command completed via API.', $auditContext);
            }

            return response()->json([
                'status' => 'success',
                'command' => $command,
            ]);
        } catch (Throwable) {
            Log::error('Artisan command failed via API.', [
                'command' => $command,
                'outcome' => 'failure',
            ]);

            return response()->json([
                'status' => 'error',
                'command' => $command,
                'message' => 'The command failed.',
            ], 500);
        }
    }
}
