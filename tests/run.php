#!/usr/bin/env php
<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit(1);
}

require_once dirname(__DIR__) . '/src/bootstrap.php';
require_once __DIR__ . '/TestCase.php';

use Tests\AssertionFailedException;
use Tests\TestCase;
use Tests\TestSkippedException;

$testFiles = array_merge(
    glob(__DIR__ . '/Unit/*Test.php') ?: [],
    glob(__DIR__ . '/Integration/*Test.php') ?: []
);
sort($testFiles, SORT_STRING);

$before = get_declared_classes();
foreach ($testFiles as $file) {
    require_once $file;
}
$after = get_declared_classes();
$newClasses = array_diff($after, $before);

$passed = 0;
$failed = 0;
$skipped = 0;

foreach ($newClasses as $className) {
    if (!is_subclass_of($className, TestCase::class)) {
        continue;
    }

    $reflection = new ReflectionClass($className);
    if ($reflection->isAbstract()) {
        continue;
    }

    foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
        if (!str_starts_with($method->getName(), 'test')) {
            continue;
        }

        $label = $className . '::' . $method->getName();
        $instance = $reflection->newInstance();

        try {
            $method->invoke($instance);
            $passed++;
            fwrite(STDOUT, "PASS  {$label}\n");
        } catch (TestSkippedException $e) {
            $skipped++;
            fwrite(STDOUT, "SKIP  {$label} ({$e->getMessage()})\n");
        } catch (AssertionFailedException|\Throwable $e) {
            $failed++;
            fwrite(STDERR, "FAIL  {$label}: {$e->getMessage()}\n");
        }
    }
}

fwrite(STDOUT, sprintf("\nSúhrn: %d prešlo, %d zlyhalo, %d preskočených.\n", $passed, $failed, $skipped));
exit($failed > 0 ? 1 : 0);
