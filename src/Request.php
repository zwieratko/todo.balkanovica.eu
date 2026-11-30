<?php

declare(strict_types=1);

namespace App;

final class Request
{
    private string $method;
    private string $path;

    /** @var array<string, string> */
    private array $headers;

    /** @var array<string, mixed> */
    private array $query;

    /** @var array<string, string> */
    private array $cookies;

    private string $rawBody;
    private bool $bodyTooLarge;
    private string $remoteAddr;

    /**
     * @param array<string, string> $headers
     * @param array<string, mixed> $query
     * @param array<string, string> $cookies
     */
    public function __construct(
        string $method,
        string $path,
        array $headers = [],
        array $query = [],
        string $rawBody = '',
        bool $bodyTooLarge = false,
        array $cookies = [],
        string $remoteAddr = '127.0.0.1'
    ) {
        $this->method = strtoupper($method);
        $this->path = self::normalizePath($path);

        $normalizedHeaders = [];
        foreach ($headers as $name => $value) {
            $normalizedHeaders[strtolower($name)] = $value;
        }
        $this->headers = $normalizedHeaders;
        $this->query = $query;
        $this->rawBody = $rawBody;
        $this->bodyTooLarge = $bodyTooLarge;
        $this->cookies = $cookies;
        $this->remoteAddr = $remoteAddr !== '' ? $remoteAddr : '127.0.0.1';
    }

    public static function fromGlobals(int $maxBodyBytes = 65536): self
    {
        $method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $path = parse_url($uri, PHP_URL_PATH);
        if (!is_string($path) || $path === '') {
            $path = '/';
        }

        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (!is_string($value)) {
                continue;
            }
            if (str_starts_with($key, 'HTTP_')) {
                $name = strtolower(str_replace('_', '-', substr($key, 5)));
                $headers[$name] = $value;
            } elseif ($key === 'CONTENT_TYPE') {
                $headers['content-type'] = $value;
            } elseif ($key === 'CONTENT_LENGTH') {
                $headers['content-length'] = $value;
            }
        }

        $rawBody = '';
        $bodyTooLarge = false;

        $contentLength = isset($headers['content-length']) ? (int) $headers['content-length'] : 0;
        if ($contentLength > $maxBodyBytes) {
            $bodyTooLarge = true;
        } else {
            $stream = fopen('php://input', 'rb');
            if ($stream !== false) {
                $chunk = fread($stream, $maxBodyBytes + 1);
                fclose($stream);
                if (is_string($chunk)) {
                    if (strlen($chunk) > $maxBodyBytes) {
                        $bodyTooLarge = true;
                    } else {
                        $rawBody = $chunk;
                    }
                }
            }
        }

        $cookies = [];
        foreach ($_COOKIE as $name => $value) {
            if (is_string($name) && is_string($value)) {
                $cookies[$name] = $value;
            }
        }

        $remoteAddr = is_string($_SERVER['REMOTE_ADDR'] ?? null) ? $_SERVER['REMOTE_ADDR'] : '127.0.0.1';

        return new self($method, $path, $headers, $_GET, $rawBody, $bodyTooLarge, $cookies, $remoteAddr);
    }

    public static function normalizePath(string $path): string
    {
        $path = '/' . ltrim($path, '/');
        if ($path !== '/') {
            $path = rtrim($path, '/');
        }
        return $path;
    }

    public function method(): string
    {
        return $this->method;
    }

    public function path(): string
    {
        return $this->path;
    }

    public function header(string $name, ?string $default = null): ?string
    {
        return $this->headers[strtolower($name)] ?? $default;
    }

    /**
     * @return array<string, mixed>
     */
    public function query(): array
    {
        return $this->query;
    }

    public function rawBody(): string
    {
        return $this->rawBody;
    }

    public function isBodyTooLarge(): bool
    {
        return $this->bodyTooLarge;
    }

    public function cookie(string $name, ?string $default = null): ?string
    {
        return $this->cookies[$name] ?? $default;
    }

    public function remoteAddr(): string
    {
        return $this->remoteAddr;
    }

    public function host(): ?string
    {
        $host = $this->header('host');
        return $host !== null && trim($host) !== '' ? strtolower(trim($host)) : null;
    }

    public function userAgent(): string
    {
        $ua = (string) ($this->header('user-agent') ?? '');
        return mb_substr(trim($ua), 0, 512);
    }

    public function isJsonContentType(): bool
    {
        $contentType = strtolower((string) ($this->header('content-type') ?? ''));
        return str_starts_with(trim($contentType), 'application/json');
    }

    /**
     * Decode JSON request body into an associative array.
     *
     * @return array<string, mixed>
     */
    public function jsonBody(): array
    {
        if ($this->bodyTooLarge) {
            throw new HttpException(413, 'payload_too_large', I18n::t('error.payload_too_large'));
        }

        $trimmed = trim($this->rawBody);
        if ($trimmed === '') {
            return [];
        }

        try {
            $decoded = json_decode($trimmed, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new HttpException(400, 'invalid_json', I18n::t('error.invalid_json'));
        }

        if (!is_array($decoded)) {
            throw new HttpException(400, 'invalid_json', I18n::t('error.invalid_json'));
        }

        return $decoded;
    }
}
