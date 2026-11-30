<?php

declare(strict_types=1);

namespace App;

final class Config
{
    /** @var array<string, mixed> */
    private array $data;

    /**
     * @param array<string, mixed> $data
     */
    public function __construct(array $data)
    {
        $this->data = $data;
    }

    public static function load(?string $path = null): self
    {
        $configPath = $path;
        if ($configPath === null) {
            $envPath = getenv('TODO_CONFIG_PATH');
            if (is_string($envPath) && $envPath !== '') {
                $configPath = $envPath;
            } else {
                $configPath = self::appRoot() . '/config/config.php';
            }
        }

        if (!is_file($configPath) || !is_readable($configPath)) {
            throw new \RuntimeException('Konfiguračný súbor sa nenašiel alebo nie je čitateľný.');
        }

        $loaded = require $configPath;
        if (!is_array($loaded)) {
            throw new \RuntimeException('Konfiguračný súbor musí vrátiť pole.');
        }

        return new self($loaded);
    }

    public static function appRoot(): string
    {
        return dirname(__DIR__);
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $segments = explode('.', $key);
        $current = $this->data;

        foreach ($segments as $segment) {
            if (!is_array($current) || !array_key_exists($segment, $current)) {
                return $default;
            }
            $current = $current[$segment];
        }

        return $current;
    }

    /**
     * @return array<string, mixed>
     */
    public function db(string $context = 'web'): array
    {
        $section = $this->get('db.' . $context);
        if (!is_array($section)) {
            throw new \RuntimeException(sprintf('Chýba konfigurácia databázy pre kontext "%s".', $context));
        }

        return $section;
    }

    public function logDir(): string
    {
        $dir = $this->get('logging.dir');
        if (is_string($dir) && $dir !== '') {
            return $dir;
        }

        return self::appRoot() . '/var/log';
    }

    public function logRetentionDays(): int
    {
        $days = $this->get('logging.retention_days', 14);
        return is_int($days) && $days > 0 ? $days : 14;
    }

    public function maxPhpErrorLogBytes(): int
    {
        $bytes = $this->get('logging.max_php_error_log_bytes', 5 * 1024 * 1024);
        return is_int($bytes) && $bytes > 0 ? $bytes : 5 * 1024 * 1024;
    }

    public function hstsEnabled(): bool
    {
        return $this->get('app.hsts_enabled', false) === true;
    }

    public function maxRequestBytes(): int
    {
        $bytes = $this->get('limits.max_request_bytes', 65536);
        return is_int($bytes) && $bytes > 0 ? $bytes : 65536;
    }
}
