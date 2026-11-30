#!/usr/bin/env php
<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit(1);
}

require_once dirname(__DIR__) . '/src/bootstrap.php';

use App\AuthService;
use App\CliPrompt;
use App\Config;
use App\Db;
use App\Logger;

$username = null;
$passwordStdin = false;
$context = 'cli';

foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--help' || $arg === '-h') {
        fwrite(STDOUT, "Použitie: php bin/create-user.php <username> [--password-stdin] [--context=cli|web]\n");
        exit(0);
    }
    if ($arg === '--password-stdin') {
        $passwordStdin = true;
    } elseif (str_starts_with($arg, '--context=')) {
        $candidate = substr($arg, strlen('--context='));
        if (!in_array($candidate, ['cli', 'web'], true)) {
            fwrite(STDERR, "Neplatný parameter --context (povolene: cli, web).\n");
            exit(2);
        }
        $context = $candidate;
    } elseif (str_starts_with($arg, '--')) {
        fwrite(STDERR, "Neznámy prepínač: {$arg}\n");
        exit(2);
    } elseif ($username === null) {
        $username = $arg;
    } else {
        fwrite(STDERR, "Neočekávaný argument: {$arg}\n");
        exit(2);
    }
}

if ($username === null || trim($username) === '') {
    fwrite(STDERR, "Použitie: php bin/create-user.php <username> [--password-stdin] [--context=cli|web]\n");
    exit(2);
}

try {
    $config = Config::load();
    $logger = Logger::fromConfig($config);
    $db = Db::fromConfig($config, $context, $logger);
    $auth = new AuthService($db, $config, null, $logger);

    AuthService::validateUsername($username);
    $password = CliPrompt::readPassword($passwordStdin, 'Heslo (min. ' . $config->minPasswordLength() . ' znakov): ', !$passwordStdin);
    $created = $auth->createUser($username, $password);

    fwrite(STDOUT, sprintf("Používateľ '%s' bol vytvorený (ID: %d).\n", $created['username'], $created['id']));
    exit(0);
} catch (\PDOException $e) {
    if ((string) $e->getCode() === '23505') {
        fwrite(STDERR, "Chyba: Používateľ s týmto menom už existuje.\n");
        exit(1);
    }
    fwrite(STDERR, "Chyba databázy: {$e->getMessage()}\n");
    exit(1);
} catch (\Throwable $e) {
    fwrite(STDERR, "Chyba: {$e->getMessage()}\n");
    exit(1);
}
