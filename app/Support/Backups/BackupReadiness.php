<?php

declare(strict_types=1);

namespace App\Support\Backups;

use Illuminate\Support\Facades\DB;
use League\Flysystem\AwsS3V3\AwsS3V3Adapter;
use RuntimeException;
use ZipArchive;

class BackupReadiness
{
    /** @var list<string> */
    private const SUPPORTED_DRIVERS = ['sqlite', 'mysql', 'mariadb', 'pgsql'];

    /** @return list<string> */
    public function validate(): array
    {
        $errors = $this->destinationErrors();

        try {
            $connection = DB::connection();
            $driverConfig = $connection->getConfig('driver');
            $databaseConfig = $connection->getConfig('database');
        } catch (\Throwable $exception) {
            return array_values(array_unique([
                ...$errors,
                'The configured database connection could not be resolved. Check DB_CONNECTION and DB_URL.',
            ]));
        }

        if (! is_string($driverConfig) || ! is_string($databaseConfig)) {
            return array_values(array_unique([
                ...$errors,
                'The configured database connection has no valid driver or database name. Check DB_CONNECTION and DB_URL.',
            ]));
        }

        $driver = $driverConfig;
        $database = $databaseConfig;

        if (! in_array($driver, self::SUPPORTED_DRIVERS, true)) {
            $errors[] = "Database driver [{$driver}] is not supported by the configured backup dumper. Use SQLite, MySQL, MariaDB, or PostgreSQL.";
        } else {
            $binary = match ($driver) {
                'mysql' => ['mysqldump'],
                'mariadb' => ['mysqldump'],
                'pgsql' => ['pg_dump'],
                'sqlite' => ['sqlite3'],
            };

            $binaryPathConfig = data_get($connection->getConfig(), 'dump.dump_binary_path', '');
            $binaryPath = is_string($binaryPathConfig) ? $binaryPathConfig : '';

            if (! $this->hasAnyBinary($binary, $binaryPath)) {
                $errors[] = 'Database dump prerequisite missing: install '.implode(' or ', $binary).' and make it available in PATH.';
            }
        }

        if ($driver === 'sqlite') {
            if ($database === '' || $database === ':memory:') {
                $errors[] = 'SQLite backups require a persistent database file; configure DB_DATABASE with a file path.';
            } elseif (! is_file($database) || ! is_readable($database)) {
                $errors[] = "The configured SQLite database file is missing or unreadable: {$database}.";
            } elseif (app()->environment('production') && $this->isUnder($database, base_path('database'))) {
                $errors[] = 'The production SQLite database must be stored outside the database/ directory because deploy.sh replaces that directory.';
            }
        }

        $mediaPaths = config('backup.backup.source.files.include', []);

        if (! is_array($mediaPaths)) {
            $errors[] = 'The required backup media paths are invalid in config/backup.php.';
            $mediaPaths = [];
        }

        foreach ($mediaPaths as $path) {
            if (! is_string($path) || ! is_dir($path) || ! is_readable($path)) {
                $pathLabel = is_string($path) ? $path : '(invalid path)';
                $errors[] = "Required backup media directory is missing or unreadable: {$pathLabel}. Create it and grant the application read access.";
            }
        }

        config(['backup.backup.source.databases' => [config('database.default')]]);

        if (app()->environment('production')) {
            $errors = [...$errors, ...$this->productionErrors()];
        }

        return array_values(array_unique($errors));
    }

    public function assertReady(): void
    {
        $errors = $this->validate();

        if ($errors !== []) {
            throw new RuntimeException("Backup preflight failed:\n- ".implode("\n- ", $errors));
        }
    }

    /** @return list<string> */
    private function productionErrors(): array
    {
        $errors = [];
        $passwordConfig = config('backup.backup.password', '');
        $password = is_string($passwordConfig) ? $passwordConfig : '';
        $encryption = config('backup.backup.encryption');

        if ($password === '') {
            $errors[] = 'BACKUP_ARCHIVE_PASSWORD must be set in production so backup archives are encrypted.';
        }

        if (! defined('ZipArchive::EM_AES_256') || ! ZipArchive::isEncryptionMethodSupported(ZipArchive::EM_AES_256)) {
            $errors[] = 'The PHP ZIP runtime must support AES-256 ZIP encryption; install a libzip build with AES encryption support.';
        }

        $cacheStoreConfig = config('cache.default');
        $cacheStore = is_string($cacheStoreConfig) ? $cacheStoreConfig : '';
        $cacheDriver = config("cache.stores.{$cacheStore}.driver");

        if (! in_array($cacheDriver, ['database', 'redis', 'memcached', 'dynamodb'], true)) {
            $errors[] = 'Production backups need a shared database, Redis, Memcached, or DynamoDB cache store for cross-host locks.';
        }

        $mailToConfig = config('backup.notifications.mail.to', '');
        $mailTo = is_string($mailToConfig) ? $mailToConfig : '';

        if ($mailTo === '' || $mailTo === 'your@example.com') {
            $errors[] = 'Set BACKUP_MAIL_TO_ADDRESS to the operator mailbox that receives backup and health alerts.';
        }

        if (! in_array($encryption, ['default', 'aes256'], true)) {
            $errors[] = 'Production backup encryption must use the ZIP default (AES-256) or AES-256 explicitly.';
        }

        return $errors;
    }

    /** @return list<string> */
    private function destinationErrors(): array
    {
        $errors = [];
        $configuredDisks = (array) config('backup.backup.destination.disks', []);
        $s3DestinationSelected = in_array('backup-s3', $configuredDisks, true);
        $localDisk = config('filesystems.disks.local', []);

        if (! is_array($localDisk) || ($localDisk['driver'] ?? null) !== 'local' || ($localDisk['visibility'] ?? null) !== 'private') {
            $errors[] = 'The local backup destination must use the private local filesystem disk.';
        }

        $disk = config('filesystems.disks.backup-s3', []);

        if (! is_array($disk)) {
            if ($s3DestinationSelected) {
                $errors[] = 'The backup-s3 destination is selected but its filesystem configuration is invalid.';
            }

            return $errors;
        }

        if (! BackupDestinationSettings::isConfigured($disk)) {
            if ($s3DestinationSelected) {
                $errors[] = 'The backup-s3 destination is selected but its dedicated settings are blank. Configure the required BACKUP_S3 settings or remove it from the destination list.';
            }

            return $errors;
        }

        $missingSettings = BackupDestinationSettings::missingSettings($disk);

        if ($missingSettings !== []) {
            $errors[] = 'Incomplete backup S3 settings. Set '.implode(', ', $missingSettings).' to enable the backup-s3 destination.';
        } elseif (! $s3DestinationSelected) {
            $errors[] = 'Complete backup S3 settings were found, but the backup-s3 destination is not enabled. Refresh the configuration cache.';
        }

        $endpointValue = $disk['endpoint'] ?? '';
        $endpoint = is_string($endpointValue) ? trim($endpointValue) : '';

        if ($endpoint !== '' && parse_url($endpoint, PHP_URL_SCHEME) !== 'https') {
            $errors[] = 'BACKUP_S3_ENDPOINT must use HTTPS when a custom endpoint is configured.';
        }

        if (($disk['visibility'] ?? null) !== 'private') {
            $errors[] = 'The backup S3 destination must use private object visibility.';
        }

        if (! class_exists(AwsS3V3Adapter::class)) {
            $errors[] = 'The Flysystem S3 adapter is missing; install league/flysystem-aws-s3-v3 before enabling backup S3 storage.';
        }

        return $errors;
    }

    /** @param list<string> $binaries */
    private function hasAnyBinary(array $binaries, string $binaryPath): bool
    {
        if ($binaryPath !== '') {
            foreach ($binaries as $binary) {
                if (is_executable(rtrim($binaryPath, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$binary)) {
                    return true;
                }
            }
        }

        $path = (string) getenv('PATH');

        foreach (explode(PATH_SEPARATOR, $path) as $directory) {
            foreach ($binaries as $binary) {
                if (is_executable(rtrim($directory, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.$binary)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function isUnder(string $path, string $directory): bool
    {
        $resolvedPath = realpath($path) ?: $path;
        $resolvedDirectory = realpath($directory) ?: $directory;
        $normalizedPath = rtrim(str_replace('\\', '/', $resolvedPath), '/');
        $normalizedDirectory = rtrim(str_replace('\\', '/', $resolvedDirectory), '/');

        return $normalizedPath === $normalizedDirectory || str_starts_with($normalizedPath, $normalizedDirectory.'/');
    }
}
