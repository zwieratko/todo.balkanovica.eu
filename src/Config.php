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

    public function maxListsPerUser(): int
    {
        $max = $this->get('limits.max_lists_per_user', 100);
        return is_int($max) && $max > 0 ? $max : 100;
    }

    public function maxTasksPerUser(): int
    {
        $max = $this->get('limits.max_tasks_per_user', 5000);
        return is_int($max) && $max > 0 ? $max : 5000;
    }

    public function maxListNameLength(): int
    {
        $max = $this->get('limits.max_list_name_length', 100);
        return is_int($max) && $max > 0 ? $max : 100;
    }

    public function maxTaskTitleLength(): int
    {
        $max = $this->get('limits.max_task_title_length', 300);
        return is_int($max) && $max > 0 ? $max : 300;
    }

    public function maxTaskNoteLength(): int
    {
        $max = $this->get('limits.max_task_note_length', 10000);
        return is_int($max) && $max > 0 ? $max : 10000;
    }

    public function secureCookies(): bool
    {
        return $this->get('security.secure_cookies', true) !== false;
    }

    public function sessionTtlSeconds(): int
    {
        $days = $this->get('security.session_ttl_days', 60);
        $validDays = is_int($days) && $days > 0 ? $days : 60;
        return $validDays * 86400;
    }

    public function sessionRefreshIntervalSeconds(): int
    {
        $seconds = $this->get('security.session_refresh_interval_seconds', 3600);
        return is_int($seconds) && $seconds >= 0 ? $seconds : 3600;
    }

    public function minPasswordLength(): int
    {
        $len = $this->get('security.min_password_length', 12);
        return is_int($len) && $len >= 12 ? $len : 12;
    }

    public function rateLimitWindowSeconds(): int
    {
        $seconds = $this->get('security.rate_limit_window_seconds', 900);
        return is_int($seconds) && $seconds > 0 ? $seconds : 900;
    }

    public function rateLimitMaxUsernameAttempts(): int
    {
        $max = $this->get('security.rate_limit_max_username_attempts', 5);
        return is_int($max) && $max > 0 ? $max : 5;
    }

    public function rateLimitMaxIpAttempts(): int
    {
        $max = $this->get('security.rate_limit_max_ip_attempts', 15);
        return is_int($max) && $max > 0 ? $max : 15;
    }

    public function purgeRetentionDays(): int
    {
        $days = $this->get('security.purge_retention_days', 30);
        return is_int($days) && $days > 0 ? $days : 30;
    }
}
