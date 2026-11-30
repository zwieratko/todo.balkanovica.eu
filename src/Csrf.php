<?php

declare(strict_types=1);

namespace App;

final class Csrf
{
    private const string CONTEXT = 'todo-csrf-v1';

    public static function tokenForRawSessionToken(string $rawToken): string
    {
        return hash_hmac('sha256', self::CONTEXT, $rawToken);
    }

    public static function verifyToken(string $expected, ?string $provided): bool
    {
        if ($provided === null || $provided === '') {
            return false;
        }

        return hash_equals($expected, $provided);
    }

    /**
     * Verify Origin / Referer / Sec-Fetch-Site against the request Host header.
     */
    public static function verifyOrigin(Request $request): void
    {
        $fetchSite = strtolower(trim((string) ($request->header('sec-fetch-site') ?? '')));
        if ($fetchSite !== '' && !in_array($fetchSite, ['same-origin', 'none'], true)) {
            throw new HttpException(403, 'origin_mismatch', I18n::t('error.origin_mismatch'));
        }

        $host = $request->host();
        $origin = $request->header('origin');
        if ($origin !== null) {
            $origin = trim($origin);
            if ($origin === '' || strtolower($origin) === 'null' || $host === null) {
                throw new HttpException(403, 'origin_mismatch', I18n::t('error.origin_mismatch'));
            }

            if (!self::urlMatchesHost($origin, $host)) {
                throw new HttpException(403, 'origin_mismatch', I18n::t('error.origin_mismatch'));
            }
            return;
        }

        $referer = $request->header('referer');
        if ($referer !== null && trim($referer) !== '') {
            if ($host === null || !self::urlMatchesHost(trim($referer), $host)) {
                throw new HttpException(403, 'origin_mismatch', I18n::t('error.origin_mismatch'));
            }
        }
    }

    private static function urlMatchesHost(string $url, string $expectedHost): bool
    {
        $parsed = parse_url($url);
        if (!is_array($parsed) || !isset($parsed['scheme'], $parsed['host'])) {
            return false;
        }

        $scheme = strtolower((string) $parsed['scheme']);
        if (!in_array($scheme, ['http', 'https'], true)) {
            return false;
        }

        $originHost = strtolower((string) $parsed['host']);
        $originPort = isset($parsed['port']) ? (int) $parsed['port'] : null;

        [$targetHost, $targetPort] = self::splitHostPort($expectedHost);
        if ($originHost !== $targetHost) {
            return false;
        }

        if ($originPort !== null && $targetPort !== null) {
            return $originPort === $targetPort;
        }

        if ($originPort !== null) {
            $defaultPort = $scheme === 'https' ? 443 : 80;
            return $originPort === $defaultPort;
        }

        if ($targetPort !== null) {
            $defaultPort = $scheme === 'https' ? 443 : 80;
            return $targetPort === $defaultPort;
        }

        return true;
    }

    /**
     * @return array{0: string, 1: int|null}
     */
    private static function splitHostPort(string $hostHeader): array
    {
        $hostHeader = strtolower(trim($hostHeader));
        if (str_starts_with($hostHeader, '[')) {
            if (preg_match('/^(\[[^\]]+\])(?::(\d+))?$/', $hostHeader, $m) === 1) {
                return [$m[1], isset($m[2]) ? (int) $m[2] : null];
            }
            return [$hostHeader, null];
        }

        $colonPos = strrpos($hostHeader, ':');
        if ($colonPos !== false) {
            $portPart = substr($hostHeader, $colonPos + 1);
            if (ctype_digit($portPart)) {
                return [substr($hostHeader, 0, $colonPos), (int) $portPart];
            }
        }

        return [$hostHeader, null];
    }
}
