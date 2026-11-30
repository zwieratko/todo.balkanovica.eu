<?php

declare(strict_types=1);

// Enforce safe PHP runtime defaults before loading any application code
// (shared hosting may enable display_errors=1 and leave error_log empty).
ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);
date_default_timezone_set('UTC');

$defaultLogDir = dirname(__DIR__) . '/var/log';
if (!is_dir($defaultLogDir)) {
    @mkdir($defaultLogDir, 0750, true);
}
if (is_dir($defaultLogDir) && is_writable($defaultLogDir)) {
    ini_set('error_log', $defaultLogDir . '/php-error.log');
}

spl_autoload_register(static function (string $class): void {
    $prefix = 'App\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }

    $relative = substr($class, strlen($prefix));
    $path = __DIR__ . '/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($path)) {
        require_once $path;
    }
});
