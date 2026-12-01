<?php

namespace App\Support;

use InvalidArgumentException;

class CorsOriginAllowlist
{
    /**
     * @return list<string>
     */
    public static function parse(string $configuredOrigins, bool $requireHttps = false): array
    {
        $origins = [];

        foreach (explode(',', $configuredOrigins) as $position => $configuredOrigin) {
            $origin = trim($configuredOrigin);

            if ($origin === '') {
                continue;
            }

            if (! self::isValidOrigin($origin) || ($requireHttps && ! str_starts_with(strtolower($origin), 'https://'))) {
                throw new InvalidArgumentException(sprintf(
                    'Invalid CORS_ALLOWED_ORIGINS entry at position %d. Use a literal %s origin with a host and optional port.',
                    $position + 1,
                    $requireHttps ? 'https' : 'http or https',
                ));
            }

            $origin = self::normalizeOrigin($origin);
            $origins[$origin] = $origin;
        }

        return array_values($origins);
    }

    private static function isValidOrigin(string $origin): bool
    {
        if (preg_match('/\Ahttps?:\/\//i', $origin) !== 1) {
            return false;
        }

        $parts = parse_url($origin);

        if (! is_array($parts)
            || ! isset($parts['scheme'], $parts['host'])
            || ! in_array(strtolower($parts['scheme']), ['http', 'https'], true)
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['path'])
            || isset($parts['query'])
            || isset($parts['fragment'])
        ) {
            return false;
        }

        if (isset($parts['port']) && $parts['port'] < 1) {
            return false;
        }

        $host = trim($parts['host'], '[]');

        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_IPV6) !== false) {
            return true;
        }

        if (str_contains($host, ':')) {
            return false;
        }

        if (preg_match('/\A[0-9.]+\z/', $host) === 1) {
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
        }

        foreach (explode('.', $host) as $label) {
            if ($label === '' || strlen($label) > 63
                || preg_match('/\A[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\z/i', $label) !== 1
            ) {
                return false;
            }
        }

        return true;
    }

    private static function normalizeOrigin(string $origin): string
    {
        $parts = parse_url($origin);

        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return $origin;
        }

        $scheme = strtolower($parts['scheme']);
        $host = strtolower($parts['host']);
        $port = $parts['port'] ?? null;

        if (($scheme === 'http' && $port === 80) || ($scheme === 'https' && $port === 443)) {
            $port = null;
        }

        return $scheme.'://'.$host.($port === null ? '' : ':'.$port);
    }
}
