<?php

declare(strict_types=1);

namespace App;

/**
 * Helpers for reading passwords safely in CLI scripts without echoing or passing secrets in argv.
 */
final class CliPrompt
{
    public static function readPassword(bool $fromStdin, string $prompt = 'Heslo: ', bool $confirm = true): string
    {
        if ($fromStdin) {
            $raw = stream_get_contents(STDIN);
            if (!is_string($raw)) {
                throw new \RuntimeException('Nepodarilo sa prečítať heslo zo štandardného vstupu.');
            }
            return rtrim($raw, "\r\n");
        }

        $password = self::promptHidden($prompt);
        if ($confirm) {
            $repeat = self::promptHidden('Potvrdenie hesla: ');
            if (!hash_equals($password, $repeat)) {
                throw new \InvalidArgumentException('Zadané heslá sa nezhodujú.');
            }
        }

        return $password;
    }

    private static function promptHidden(string $label): string
    {
        fwrite(STDOUT, $label);

        $isTty = function_exists('stream_isatty') ? @stream_isatty(STDIN) : false;
        if ($isTty) {
            @shell_exec('stty -echo 2>/dev/null');
        }

        try {
            $line = fgets(STDIN);
        } finally {
            if ($isTty) {
                @shell_exec('stty echo 2>/dev/null');
                fwrite(STDOUT, "\n");
            }
        }

        if (!is_string($line)) {
            throw new \RuntimeException('Nepodarilo sa prečítať vstup.');
        }

        return rtrim($line, "\r\n");
    }
}
