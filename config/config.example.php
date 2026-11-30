<?php

declare(strict_types=1);

/**
 * Sample configuration file.
 * Copy to config/config.php (gitignored, chmod 600) and replace placeholder values.
 * Never commit real domains, credentials, IP addresses, or hosting paths.
 */
return [
    'app' => [
        'url' => 'https://todo.example.org',
        'healthcheck_url' => 'https://todo.example.org/healthz',
        'timezone' => 'Europe/Bratislava',
        // Enable HSTS only after HTTPS redirection is verified on hosting.
        'hsts_enabled' => false,
    ],

    'db' => [
        // Web (PHP-FPM) connection on shared hosting: no SSL on local DB socket/host.
        'web' => [
            'host' => 'localhost',
            'port' => 5432,
            'dbname' => 'todo_app',
            'user' => 'todo_user',
            'password' => 'CHANGE_ME',
            'sslmode' => 'disable',
            'sslrootcert' => null,
            'connect_timeout' => 5,
        ],

        // CLI / cron connection on hosting: public DB hostname with strict TLS verification.
        'cli' => [
            'host' => 'db.example.org',
            'port' => 5432,
            'dbname' => 'todo_app',
            'user' => 'todo_user',
            'password' => 'CHANGE_ME',
            'sslmode' => 'verify-full',
            'sslrootcert' => '/etc/ssl/certs/ca-certificates.crt',
            'connect_timeout' => 5,
        ],
    ],

    'logging' => [
        'dir' => __DIR__ . '/../var/log',
        'retention_days' => 14,
        'max_php_error_log_bytes' => 5 * 1024 * 1024,
    ],

    'limits' => [
        'max_request_bytes' => 65536,
        'max_lists_per_user' => 100,
        'max_tasks_per_user' => 5000,
        'max_list_name_length' => 100,
        'max_task_title_length' => 300,
        'max_task_note_length' => 10000,
    ],

    'security' => [
        // Must remain true in production (HTTPS, __Host- cookie prefix).
        // Set to false only for local HTTP development.
        'secure_cookies' => true,
        'session_ttl_days' => 60,
        'session_refresh_interval_seconds' => 3600,
        'min_password_length' => 12,
        'rate_limit_window_seconds' => 900,
        'rate_limit_max_username_attempts' => 5,
        'rate_limit_max_ip_attempts' => 15,
        'purge_retention_days' => 30,
    ],
];
