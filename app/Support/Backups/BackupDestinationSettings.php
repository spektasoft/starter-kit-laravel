<?php

declare(strict_types=1);

namespace App\Support\Backups;

final class BackupDestinationSettings
{
    /** @var array<string, string> */
    private const REQUIRED_SETTINGS = [
        'key' => 'BACKUP_S3_ACCESS_KEY',
        'secret' => 'BACKUP_S3_SECRET_KEY',
        'region' => 'BACKUP_S3_REGION',
        'bucket' => 'BACKUP_S3_BUCKET',
        'root' => 'BACKUP_S3_ROOT',
    ];

    /** @param array<array-key, mixed> $settings
     * @return list<string>
     */
    public static function destinationDisks(array $settings): array
    {
        if (self::isConfigured($settings) && self::missingSettings($settings) === []) {
            return ['local', 'backup-s3'];
        }

        return ['local'];
    }

    /** @param array<array-key, mixed> $settings */
    public static function isConfigured(array $settings): bool
    {
        foreach (['key', 'secret', 'bucket', 'root', 'endpoint'] as $setting) {
            if (self::isFilled($settings[$setting] ?? null)) {
                return true;
            }
        }

        return self::isEnabled($settings['use_path_style_endpoint'] ?? false);
    }

    /** @param array<array-key, mixed> $settings
     * @return list<string>
     */
    public static function missingSettings(array $settings): array
    {
        if (! self::isConfigured($settings)) {
            return [];
        }

        $missing = [];

        foreach (self::REQUIRED_SETTINGS as $setting => $environmentVariable) {
            if (! self::isFilled($settings[$setting] ?? null)) {
                $missing[] = $environmentVariable;
            }
        }

        return $missing;
    }

    private static function isFilled(mixed $value): bool
    {
        return is_string($value) && trim($value) !== '';
    }

    private static function isEnabled(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        return is_string($value) && in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on'], true);
    }
}
