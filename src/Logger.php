<?php

declare(strict_types=1);

namespace App;

final class Logger
{
    /** @var list<string> */
    private const array SENSITIVE_KEYS = [
        'password',
        'pass',
        'pwd',
        'token',
        'secret',
        'cookie',
        'authorization',
        'csrf',
        'dsn',
        'session',
    ];

    private string $logDir;
    private int $retentionDays;
    private int $maxPhpErrorLogBytes;

    public function __construct(string $logDir, int $retentionDays = 14, int $maxPhpErrorLogBytes = 5242880)
    {
        $this->logDir = rtrim($logDir, '/');
        $this->retentionDays = max(1, $retentionDays);
        $this->maxPhpErrorLogBytes = max(65536, $maxPhpErrorLogBytes);

        if (!is_dir($this->logDir)) {
            @mkdir($this->logDir, 0750, true);
        }

        $this->configurePhpErrorLog();
    }

    public static function fromConfig(Config $config): self
    {
        return new self(
            $config->logDir(),
            $config->logRetentionDays(),
            $config->maxPhpErrorLogBytes()
        );
    }

    /**
     * @param array<string, mixed> $context
     */
    public function info(string $message, array $context = []): void
    {
        $this->log('INFO', $message, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function warning(string $message, array $context = []): void
    {
        $this->log('WARNING', $message, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function error(string $message, array $context = []): void
    {
        $this->log('ERROR', $message, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function log(string $level, string $message, array $context = []): void
    {
        if (!is_dir($this->logDir) || !is_writable($this->logDir)) {
            return;
        }

        $date = gmdate('Y-m-d');
        $file = $this->logDir . '/app-' . $date . '.log';
        $isNewDailyFile = !is_file($file);

        $sanitized = $this->sanitizeContext($context);
        $entry = sprintf(
            "[%s] %s %s%s\n",
            gmdate('Y-m-d\TH:i:s\Z'),
            strtoupper($level),
            $this->sanitizeString($message),
            $sanitized === [] ? '' : ' ' . json_encode($sanitized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );

        @file_put_contents($file, $entry, FILE_APPEND | LOCK_EX);

        if ($isNewDailyFile) {
            $this->rotateOldLogs();
        }
    }

    public function rotateOldLogs(): void
    {
        $cutoff = time() - ($this->retentionDays * 86400);
        $files = glob($this->logDir . '/app-*.log');
        if (is_array($files)) {
            foreach ($files as $path) {
                $mtime = @filemtime($path);
                if ($mtime !== false && $mtime < $cutoff) {
                    @unlink($path);
                }
            }
        }

        $phpLog = $this->logDir . '/php-error.log';
        if (is_file($phpLog)) {
            $size = @filesize($phpLog);
            if ($size !== false && $size > $this->maxPhpErrorLogBytes) {
                $archived = $this->logDir . '/php-error-' . gmdate('YmdHis') . '.log';
                @rename($phpLog, $archived);
            }
        }

        $archivedPhpLogs = glob($this->logDir . '/php-error-*.log');
        if (is_array($archivedPhpLogs)) {
            foreach ($archivedPhpLogs as $path) {
                $mtime = @filemtime($path);
                if ($mtime !== false && $mtime < $cutoff) {
                    @unlink($path);
                }
            }
        }
    }

    private function configurePhpErrorLog(): void
    {
        if (is_dir($this->logDir) && is_writable($this->logDir)) {
            ini_set('error_log', $this->logDir . '/php-error.log');
        }
    }

    /**
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    private function sanitizeContext(array $context): array
    {
        $result = [];
        foreach ($context as $key => $value) {
            $keyLower = strtolower((string) $key);
            if ($this->isSensitiveKey($keyLower)) {
                $result[$key] = '[REDACTED]';
                continue;
            }

            if (is_array($value)) {
                $result[$key] = $this->sanitizeContext($value);
            } elseif (is_string($value)) {
                $result[$key] = $this->sanitizeString($value);
            } elseif (is_scalar($value) || $value === null) {
                $result[$key] = $value;
            } else {
                $result[$key] = get_debug_type($value);
            }
        }

        return $result;
    }

    private function isSensitiveKey(string $keyLower): bool
    {
        foreach (self::SENSITIVE_KEYS as $needle) {
            if (str_contains($keyLower, $needle)) {
                return true;
            }
        }

        return false;
    }

    private function sanitizeString(string $text): string
    {
        // Strip control characters (newlines) to prevent log forging
        return preg_replace('/[\r\n\t]+/', ' ', $text) ?? $text;
    }
}
