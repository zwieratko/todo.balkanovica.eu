#!/usr/bin/env php
<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit(1);
}

require_once dirname(__DIR__) . '/src/bootstrap.php';

use App\Config;
use App\Db;
use App\Logger;
use App\PurgeService;

$context = 'cli';
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--context=')) {
        $candidate = substr($arg, strlen('--context='));
        if (in_array($candidate, ['cli', 'web'], true)) {
            $context = $candidate;
        } else {
            fwrite(STDERR, "Neplatný parameter --context (povolene: cli, web).\n");
            exit(2);
        }
    }
}

try {
    $config = Config::load();
    $logger = Logger::fromConfig($config);
    $db = Db::fromConfig($config, $context, $logger);
    $purger = new PurgeService($db, $config->purgeRetentionDays());

    $stats = $purger->purge();
    $logger->info('Purge completed', $stats);
    fwrite(
        STDOUT,
        sprintf(
            "Vyčistené: %d sessions, %d pokusov o prihlásenie, %d položiek, %d zoznamov.\n",
            $stats['sessions'],
            $stats['login_attempts'],
            $stats['tasks'],
            $stats['lists']
        )
    );
    exit(0);
} catch (\Throwable $e) {
    fwrite(STDERR, "Čistenie zlyhalo: {$e->getMessage()}\n");
    exit(1);
}
