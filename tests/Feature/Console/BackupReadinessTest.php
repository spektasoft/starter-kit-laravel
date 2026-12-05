<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use App\Support\Backups\BackupCommandGuard;
use App\Support\Backups\BackupDestinationSettings;
use App\Support\Backups\BackupReadiness;
use Illuminate\Console\Application;
use Illuminate\Console\Command;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Mockery;
use RuntimeException;
use Spatie\Backup\BackupDestination\BackupDestination;
use Spatie\Backup\BackupDestination\BackupDestinationFactory;
use Spatie\Backup\Config\Config as BackupConfig;
use Spatie\Backup\Exceptions\BackupFailed;
use Spatie\Backup\Tasks\Backup\BackupJob;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

class BackupReadinessTest extends TestCase
{
    public function test_default_sqlite_connection_is_selected_for_backup(): void
    {
        $defaultConnection = config('database.default');

        $this->assertIsString($defaultConnection);

        app(BackupReadiness::class)->validate();

        $this->assertSame([$defaultConnection], config('backup.backup.source.databases'));
    }

    public function test_local_is_the_only_destination_when_s3_settings_are_blank_or_only_region_is_set(): void
    {
        $settings = $this->backupS3Settings(['region' => 'us-east-1']);

        $this->assertFalse(BackupDestinationSettings::isConfigured($settings));
        $this->assertSame(['local'], BackupDestinationSettings::destinationDisks($settings));
        $this->assertSame([], BackupDestinationSettings::missingSettings($settings));
    }

    public function test_complete_s3_settings_select_local_then_s3_and_partial_settings_name_missing_values(): void
    {
        $complete = $this->backupS3Settings([
            'key' => 'backup-writer',
            'secret' => 'temporary-secret',
            'bucket' => 'test-backups',
            'root' => 'application-backups',
        ]);
        $partial = $this->backupS3Settings(['key' => 'backup-writer']);

        $this->assertSame(['local', 'backup-s3'], BackupDestinationSettings::destinationDisks($complete));
        $this->assertSame(['local'], BackupDestinationSettings::destinationDisks($partial));
        $this->assertSame(
            ['BACKUP_S3_SECRET_KEY', 'BACKUP_S3_BUCKET', 'BACKUP_S3_ROOT'],
            BackupDestinationSettings::missingSettings($partial),
        );
    }

    public function test_local_only_destinations_are_shared_by_backup_monitoring_and_cleanup(): void
    {
        $disks = BackupDestinationSettings::destinationDisks($this->backupS3Settings(['region' => 'us-east-1']));
        config([
            'backup.backup.destination.disks' => $disks,
            'backup.monitor_backups.0.disks' => $disks,
        ]);

        $backupConfiguration = config('backup');
        $this->assertIsArray($backupConfiguration);
        $spatieConfig = BackupConfig::fromArray($backupConfiguration);
        $cleanupDisks = BackupDestinationFactory::createFromArray($spatieConfig)
            ->map(fn (BackupDestination $destination): string => $destination->diskName())
            ->values()
            ->all();

        $this->assertSame(['local'], config('backup.backup.destination.disks'));
        $this->assertSame(['local'], config('backup.monitor_backups.0.disks'));
        $this->assertSame(['local'], $cleanupDisks);
    }

    public function test_partial_s3_settings_fail_readiness_with_missing_values(): void
    {
        config([
            'filesystems.disks.backup-s3' => $this->backupS3Settings(['key' => 'backup-writer']) + [
                'driver' => 's3',
                'visibility' => 'private',
            ],
            'backup.backup.destination.disks' => ['local'],
        ]);

        $errors = app(BackupReadiness::class)->validate();

        $this->assertContains(
            'Incomplete backup S3 settings. Set BACKUP_S3_SECRET_KEY, BACKUP_S3_BUCKET, BACKUP_S3_ROOT to enable the backup-s3 destination.',
            $errors,
        );
    }

    public function test_backup_readiness_rejects_a_non_private_local_destination(): void
    {
        config(['filesystems.disks.local.visibility' => 'public']);

        $errors = app(BackupReadiness::class)->validate();

        $this->assertContains('The local backup destination must use the private local filesystem disk.', $errors);
    }

    public function test_production_local_only_readiness_keeps_encryption_requirement_without_s3_requirement(): void
    {
        $this->app['env'] = 'production';
        config([
            'backup.backup.password' => '',
            'backup.backup.destination.disks' => ['local'],
            'backup.monitor_backups.0.disks' => ['local'],
            'filesystems.disks.backup-s3' => $this->backupS3Settings(['region' => 'us-east-1']) + [
                'driver' => 's3',
                'visibility' => 'private',
            ],
        ]);

        $errors = app(BackupReadiness::class)->validate();

        $this->assertContains('BACKUP_ARCHIVE_PASSWORD must be set in production so backup archives are encrypted.', $errors);
        $this->assertSame([], array_values(array_filter($errors, fn (string $error): bool => str_contains($error, 'backup-s3') || str_contains($error, 'BACKUP_S3'))));
    }

    public function test_production_preflight_accepts_local_only_storage_when_other_requirements_are_met(): void
    {
        $this->app['env'] = 'production';
        config([
            'database.default' => 'backup_test',
            'database.connections.backup_test' => [
                'driver' => 'mysql',
                'database' => 'application',
            ],
            'backup.backup.password' => 'test-archive-password',
            'backup.backup.encryption' => 'default',
            'backup.backup.destination.disks' => ['local'],
            'backup.monitor_backups.0.disks' => ['local'],
            'backup.notifications.mail.to' => 'operator@example.com',
            'cache.default' => 'database',
            'filesystems.disks.backup-s3' => $this->backupS3Settings(['region' => 'us-east-1']) + [
                'driver' => 's3',
                'visibility' => 'private',
            ],
        ]);
        DB::purge('backup_test');

        $errors = app(BackupReadiness::class)->validate();

        $this->assertSame([], $errors);
        $this->assertSame(['local'], config('backup.backup.destination.disks'));
        $this->assertSame(['local'], config('backup.monitor_backups.0.disks'));
    }

    public function test_s3_write_failure_keeps_the_prior_local_archive_and_throws(): void
    {
        $archive = tempnam(sys_get_temp_dir(), 'backup-archive-');
        $localCopy = tempnam(sys_get_temp_dir(), 'backup-local-copy-');
        $this->assertNotFalse($archive);
        $this->assertNotFalse($localCopy);
        file_put_contents($archive, 'encrypted archive fixture');
        unlink($localCopy);

        try {
            $config = config('backup');
            $this->assertIsArray($config);
            $this->assertIsArray($config['backup']);
            $this->assertIsArray($config['backup']['destination']);
            $config['backup']['destination']['continue_on_failure'] = false;
            $job = new BackupJob(BackupConfig::fromArray($config));
            $local = new TestBackupDestination('local',
                static function (string $path) use ($localCopy): void {
                    if (! copy($path, $localCopy)) {
                        throw new RuntimeException('Could not preserve the local backup fixture.');
                    }
                },
            );
            $s3 = new TestBackupDestination('backup-s3', static function (): void {
                throw new RuntimeException('S3 write failed.');
            });
            $job->setBackupDestinations($this->backupDestinations([$local, $s3]));
            $copyMethod = new \ReflectionMethod(BackupJob::class, 'copyToBackupDestinations');
            $copyMethod->setAccessible(true);

            try {
                $copyMethod->invoke($job, $archive);
                $this->fail('The S3 write failure should fail the backup job.');
            } catch (BackupFailed $exception) {
                $this->assertStringContainsString('S3 write failed.', $exception->getMessage());
                $this->assertSame('backup-s3', $exception->backupDestination?->diskName());
                $this->assertFileExists($localCopy);
            }
        } finally {
            if (is_file($archive)) {
                unlink($archive);
            }

            if (is_file($localCopy)) {
                unlink($localCopy);
            }
        }
    }

    public function test_scheduled_backup_failure_does_not_run_retention_cleanup(): void
    {
        $readiness = Mockery::mock(BackupReadiness::class);
        $readiness->shouldReceive('assertReady')->once();
        $this->instance(BackupReadiness::class, $readiness);

        $commandGuard = Mockery::mock(BackupCommandGuard::class);
        $commandGuard->shouldReceive('runProtected')
            ->once()
            ->andReturnUsing(static fn (callable $callback): mixed => $callback());
        $this->instance(BackupCommandGuard::class, $commandGuard);

        $kernel = app(Kernel::class);
        $getArtisan = new \ReflectionMethod($kernel, 'getArtisan');
        $getArtisan->setAccessible(true);
        $artisan = $getArtisan->invoke($kernel);
        $this->assertInstanceOf(Application::class, $artisan);
        $failedBackup = new class extends Command
        {
            protected $signature = 'backup:run';

            public function handle(): int
            {
                return self::FAILURE;
            }
        };
        $cleanup = new class extends Command
        {
            public int $runs = 0;

            protected $signature = 'backup:clean';

            public function handle(): int
            {
                $this->runs++;

                return self::SUCCESS;
            }
        };
        $artisan->add($failedBackup);
        $artisan->add($cleanup);

        $exitCode = Artisan::call('backup:run-protected', ['--scheduled' => true]);

        $this->assertSame(1, $exitCode);
        $this->assertSame(0, $cleanup->runs);
    }

    public function test_deploy_script_completes_protected_backup_before_maintenance_and_migrations(): void
    {
        $deployScript = file_get_contents(base_path('deploy.sh'));
        $this->assertIsString($deployScript);
        $deploymentPosition = strpos($deployScript, "echo 'Creating protected pre-release backup...'");
        $this->assertNotFalse($deploymentPosition);

        $backupPosition = strpos($deployScript, '(cd "$current" && php artisan backup:run-protected)', $deploymentPosition);
        $this->assertNotFalse($backupPosition);

        $backupFailurePosition = strpos($deployScript, "|| fail 'protected pre-release backup failed'", $backupPosition);
        $this->assertNotFalse($backupFailurePosition);

        $maintenancePosition = strpos($deployScript, '(cd "$current" && php artisan down)', $backupFailurePosition);
        $this->assertNotFalse($maintenancePosition);

        $migrationPosition = strpos($deployScript, '(cd "$final_release" && php artisan migrate --force)', $maintenancePosition);

        $this->assertNotFalse($migrationPosition);
        $this->assertLessThan($backupFailurePosition, $backupPosition);
        $this->assertLessThan($maintenancePosition, $backupFailurePosition);
        $this->assertLessThan($migrationPosition, $maintenancePosition);
    }

    public function test_sql_server_is_rejected_with_a_supported_driver_message(): void
    {
        config([
            'database.default' => 'backup_test',
            'database.connections.backup_test' => [
                'driver' => 'sqlsrv',
                'database' => 'application',
            ],
        ]);
        DB::purge('backup_test');

        $errors = app(BackupReadiness::class)->validate();

        $this->assertContains(
            'Database driver [sqlsrv] is not supported by the configured backup dumper. Use SQLite, MySQL, MariaDB, or PostgreSQL.',
            $errors,
        );
    }

    public function test_connection_url_driver_is_used_for_backup_preflight(): void
    {
        config([
            'database.default' => 'url_test',
            'database.connections.url_test' => [
                'driver' => 'sqlite',
                'url' => 'mysql://user:secret@127.0.0.1/application',
                'database' => ':memory:',
            ],
        ]);
        DB::purge('url_test');

        $errors = app(BackupReadiness::class)->validate();

        $this->assertNotContains(
            'Database driver [sqlite] is not supported by the configured backup dumper. Use SQLite, MySQL, MariaDB, or PostgreSQL.',
            $errors,
        );
        $this->assertNotContains(
            'Database driver [mysql] is not supported by the configured backup dumper. Use SQLite, MySQL, MariaDB, or PostgreSQL.',
            $errors,
        );
        $this->assertNotContains(
            'Database dump prerequisite missing: install sqlite3 and make it available in PATH.',
            $errors,
        );
        $this->assertNotContains(
            'SQLite backups require a persistent database file; configure DB_DATABASE with a file path.',
            $errors,
        );
        $this->assertSame(['url_test'], config('backup.backup.source.databases'));
    }

    public function test_direct_package_backup_command_uses_the_readiness_guard(): void
    {
        config(['cache.default' => 'array']);
        config([
            'database.default' => 'backup_test',
            'database.connections.backup_test' => [
                'driver' => 'sqlsrv',
                'database' => 'application',
            ],
        ]);
        DB::purge('backup_test');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Database driver [sqlsrv] is not supported');

        Event::dispatch(new CommandStarting(
            'backup:run',
            new ArrayInput([]),
            new BufferedOutput,
        ));
    }

    public function test_scheduled_preflight_failure_sends_one_actionable_mail_alert(): void
    {
        config(['cache.default' => 'array']);
        config([
            'database.default' => 'backup_test',
            'database.connections.backup_test' => [
                'driver' => 'sqlsrv',
                'database' => 'application',
            ],
            'backup.notifications.mail.to' => 'operator@example.com',
        ]);
        DB::purge('backup_test');
        Mail::shouldReceive('raw')
            ->once()
            ->withArgs(fn (string $message): bool => str_contains($message, 'Database driver [sqlsrv] is not supported'));

        $exitCode = Artisan::call('backup:run-protected', ['--scheduled' => true]);

        $this->assertSame(1, $exitCode);
    }

    public function test_scheduled_backup_owns_cleanup_and_there_is_no_separate_cleanup_schedule(): void
    {
        config(['cache.default' => 'array']);
        Artisan::call('schedule:list');
        $commands = collect(app(Schedule::class)->events())
            ->map(fn ($event): string => $event->command ?? '')
            ->all();

        $this->assertTrue(collect($commands)->contains(fn (string $command): bool => str_contains($command, 'backup:run-protected --scheduled')));
        $this->assertFalse(collect($commands)->contains(fn (string $command): bool => str_contains($command, 'backup:clean')));
        $source = file_get_contents(app_path('Console/Commands/RunProtectedBackup.php'));
        $this->assertIsString($source);
        $this->assertStringContainsString("return \$this->call('backup:clean')", $source);
    }

    /** @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function backupS3Settings(array $overrides = []): array
    {
        return array_replace([
            'key' => '',
            'secret' => '',
            'region' => 'us-east-1',
            'bucket' => '',
            'root' => '',
            'endpoint' => '',
            'use_path_style_endpoint' => false,
        ], $overrides);
    }

    /** @param list<BackupDestination> $destinations
     * @return Collection<int, BackupDestination>
     */
    private function backupDestinations(array $destinations): Collection
    {
        return new Collection($destinations);
    }
}

final class TestBackupDestination extends BackupDestination
{
    /** @param \Closure(string): void $writer */
    public function __construct(string $diskName, private \Closure $writer)
    {
        parent::__construct(null, 'laravel', $diskName);
    }

    public function isReachable(): bool
    {
        return true;
    }

    public function write(string $file): void
    {
        ($this->writer)($file);
    }
}
