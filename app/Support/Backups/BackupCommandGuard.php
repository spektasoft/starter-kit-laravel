<?php

declare(strict_types=1);

namespace App\Support\Backups;

use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

class BackupCommandGuard
{
    private bool $insideProtectedCommand = false;

    private ?Lock $directCommandLock = null;

    /**
     * @template TResult
     *
     * @param  callable(): TResult  $callback
     * @return TResult
     */
    public function runProtected(callable $callback): mixed
    {
        $this->insideProtectedCommand = true;

        try {
            return $callback();
        } finally {
            $this->insideProtectedCommand = false;
        }
    }

    public function commandStarting(CommandStarting $event): void
    {
        if ($event->command !== 'backup:run' || $this->insideProtectedCommand) {
            return;
        }

        if (app()->environment('production')) {
            foreach (['config', 'destination-path', 'only-to-disk', 'db-name', 'exclude', 'disable-notifications'] as $option) {
                if (array_key_exists($option, $event->input->getOptions()) && $event->input->getOption($option)) {
                    throw new RuntimeException("Production backups cannot override the protected {$option} option.");
                }
            }
        }

        app(BackupReadiness::class)->assertReady();

        try {
            $lockSeconds = config('backup.lock_seconds', 21600);
            $lock = Cache::lock('backup:run', is_int($lockSeconds) ? $lockSeconds : 21600);
            $acquired = $lock->get();
        } catch (Throwable $exception) {
            throw new RuntimeException('The shared backup lock is unavailable. Check the cache store and its lock table or service.', 0, $exception);
        }

        if (! $acquired) {
            throw new RuntimeException('Another backup is already running on this application.');
        }

        $this->directCommandLock = $lock;
    }

    public function commandFinished(CommandFinished $event): void
    {
        if ($event->command !== 'backup:run' || $this->directCommandLock === null) {
            return;
        }

        $lock = $this->directCommandLock;
        $this->directCommandLock = null;
        $lock->release();
    }
}
