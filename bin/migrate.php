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
use App\DbConnectionException;
use App\Logger;
use App\Migrator;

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
    $migrator = new Migrator($db, Config::appRoot() . '/migrations', $logger);

    $applied = $migrator->migrate();
    if ($applied === []) {
        fwrite(STDOUT, "Žiadne nové migrácie na spustenie.\n");
    } else {
        foreach ($applied as $version) {
            fwrite(STDOUT, "Aplikovaná migrácia: {$version}\n");
        }
    }

    exit(0);
} catch (DbConnectionException $e) {
    fwrite(STDERR, "Chyba pripojenia k databáze ({$context}): {$e->getMessage()}\n");
    if ($context === 'cli') {
        fwrite(
            STDERR,
            "Tip: Ak hostingový DB server nepodporuje SSL z CLI, over nastavenie db.cli.sslmode alebo spusti migrácie zo správcovho zariadenia.\n"
        );
    }
    exit(1);
} catch (\Throwable $e) {
    fwrite(STDERR, "Migrácia zlyhala: {$e->getMessage()}\n");
    exit(1);
}
