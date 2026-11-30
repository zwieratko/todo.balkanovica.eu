<?php

declare(strict_types=1);

namespace Tests;

final class AssertionFailedException extends \RuntimeException
{
}

final class TestSkippedException extends \RuntimeException
{
}

abstract class TestCase
{
    protected function skip(string $reason): never
    {
        throw new TestSkippedException($reason);
    }

    protected function assertSame(mixed $expected, mixed $actual, string $message = ''): void
    {
        if ($expected !== $actual) {
            $detail = sprintf(
                'Očakávané: %s, skutočné: %s',
                var_export($expected, true),
                var_export($actual, true)
            );
            throw new AssertionFailedException($message !== '' ? "{$message} ({$detail})" : $detail);
        }
    }

    protected function assertTrue(bool $condition, string $message = 'Očakávané true.'): void
    {
        if (!$condition) {
            throw new AssertionFailedException($message);
        }
    }

    protected function assertFalse(bool $condition, string $message = 'Očakávané false.'): void
    {
        if ($condition) {
            throw new AssertionFailedException($message);
        }
    }

    protected function assertContains(string $needle, string $haystack, string $message = ''): void
    {
        if (!str_contains($haystack, $needle)) {
            $detail = sprintf('Reťazec "%s" sa nenašiel v "%s".', $needle, $haystack);
            throw new AssertionFailedException($message !== '' ? "{$message} ({$detail})" : $detail);
        }
    }

    protected function assertNotContains(string $needle, string $haystack, string $message = ''): void
    {
        if (str_contains($haystack, $needle)) {
            $detail = sprintf('Reťazec "%s" sa nemal nachádzať v "%s".', $needle, $haystack);
            throw new AssertionFailedException($message !== '' ? "{$message} ({$detail})" : $detail);
        }
    }

    /**
     * @param class-string<\Throwable> $exceptionClass
     */
    protected function assertThrows(string $exceptionClass, callable $fn, string $message = ''): void
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            if ($e instanceof $exceptionClass) {
                return;
            }
            throw new AssertionFailedException(
                sprintf('Očakávaná výnimka %s, ale vyhodená bola %s.', $exceptionClass, $e::class)
            );
        }

        throw new AssertionFailedException(
            $message !== '' ? $message : sprintf('Očakávaná výnimka %s nebola vyhodená.', $exceptionClass)
        );
    }
}
