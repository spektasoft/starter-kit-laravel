<?php

namespace App\Filament\Pages;

use App\Models\User;
use App\Support\Backups\BackupReadiness;
use App\Support\SecurityEvent;
use Filament\Notifications\Notification;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Artisan;
use ShuvroRoy\FilamentSpatieLaravelBackup\Pages\Backups as BaseBackups;
use Throwable;

class Backups extends BaseBackups
{
    public static function canAccess(): bool
    {
        $user = User::auth();
        if ($user === null) {
            return false;
        }

        return $user->can('page_Backups');
    }

    public function getTitle(): string|Htmlable
    {
        return __('filament-spatie-backup::backup.pages.backups.navigation.label');
    }

    public function create(string $option = ''): void
    {
        $actorId = SecurityEvent::actorId();
        $errors = app(BackupReadiness::class)->validate();

        if ($errors !== []) {
            SecurityEvent::record('maintenance.queue', 'failure', $actorId, 'command', 'backup:run-protected');
            Notification::make()
                ->title('Backup could not be queued')
                ->body(implode(' ', $errors))
                ->danger()
                ->send();

            return;
        }

        $option = strtolower($option);
        $options = match (true) {
            str_contains($option, 'db'), str_contains($option, 'database') => ['--only-db' => true],
            str_contains($option, 'file') => ['--only-files' => true],
            default => [],
        };

        $queued = false;
        try {
            Artisan::queue('backup:run-protected', $options);
            $queued = true;
            $this->dispatch('close-modal', id: 'backup-option');
            Notification::make()
                ->title('Backup queued')
                ->success()
                ->send();
        } catch (Throwable) {
            Notification::make()
                ->title('Backup could not be queued')
                ->body('Check the application queue and logs for details.')
                ->danger()
                ->send();
        } finally {
            SecurityEvent::record('maintenance.queue', $queued ? 'success' : 'failure', $actorId, 'command', 'backup:run-protected');
        }
    }
}
