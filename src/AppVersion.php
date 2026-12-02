<?php

declare(strict_types=1);

namespace App;

final class AppVersion
{
    public const string DEFAULT_VERSION = 'dev-v1';

    public static function current(?string $path = null): string
    {
        $filePath = $path ?? (Config::appRoot() . '/var/cache-version');
        if (is_file($filePath) && is_readable($filePath)) {
            $raw = trim((string) @file_get_contents($filePath));
            if ($raw !== '' && preg_match('/^[a-zA-Z0-9._-]{1,64}$/', $raw) === 1) {
                return $raw;
            }
        }

        return self::DEFAULT_VERSION;
    }
}
