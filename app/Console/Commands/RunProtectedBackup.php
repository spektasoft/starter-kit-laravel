<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Support\Backups\BackupCommandGuard;
use App\Support\Backups\BackupReadiness;
use Illuminate\Console\Command;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

class RunProtectedBackup extends Command
{
    protected $signature = 'backup:run-protected {--only-db} {--only-files} {--scheduled}';

    protected $description = 'Validate backup protection and create a backup';

    public function handle(BackupReadiness $readiness, BackupCommandGuard $guard): int
    {
        try {
            $readiness->assertReady();
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());
            $this->alertScheduledFailure($exception->getMessage());

            return self::FAILURE;
        }

        try {
            $lockSecondsConfig = config('backup.lock_seconds', 21600);
            $lockSeconds = is_int($lockSecondsConfig) ? $lockSecondsConfig : 21600;
            $lock = Cache::lock('backup:run', $lockSeconds);

            if (! $lock->get()) {
                $message = 'Another backup is already running on this application.';
                $this->error($message);
                $this->alertScheduledFailure($message);

                return self::FAILURE;
            }
        } catch (Throwable) {
            $message = 'The shared backup lock is unavailable. Check the cache store and its lock table or service.';
            $this->error($message);
            $this->alertScheduledFailure($message);

            return self::FAILURE;
        }

        try {
            $options = array_filter([
                '--only-db' => $this->option('only-db'),
                '--only-files' => $this->option('only-files'),
            ]);
            $result = $guard->runProtected(fn (): int => $this->call('backup:run', $options));

            if ($result === self::SUCCESS && $this->option('scheduled') && ! $this->option('only-db') && ! $this->option('only-files')) {
                return $this->call('backup:clean');
            }

            return $result;
        } finally {
            $lock->release();
        }
    }

    private function alertScheduledFailure(string $message): void
    {
        if (! $this->option('scheduled')) {
            return;
        }

        Log::error('Scheduled protected backup did not start.', ['reason' => $message]);

        try {
            $recipient = config('backup.notifications.mail.to');
            if (is_string($recipient) && filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
                Mail::raw("The scheduled backup could not start. {$message}", function (Message $mail) use ($recipient): void {
                    $mail->to($recipient)->subject('Scheduled backup could not start');
                });
            }
        } catch (Throwable $exception) {
            Log::error('Could not send scheduled backup preflight alert.', ['exception' => $exception::class]);
        }
    }
}
