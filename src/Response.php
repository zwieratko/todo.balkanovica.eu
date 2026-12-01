<?php

declare(strict_types=1);

namespace App;

final class Response
{
    private int $status;

    /** @var array<string, string> */
    private array $headers;

    /** @var list<string> */
    private array $cookies;

    private string $body;

    /**
     * @param array<string, string> $headers
     * @param list<string> $cookies
     */
    public function __construct(int $status = 200, array $headers = [], string $body = '', array $cookies = [])
    {
        $this->status = $status;
        $this->headers = $headers;
        $this->body = $body;
        $this->cookies = $cookies;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, string> $headers
     */
    public static function json(array $data, int $status = 200, array $headers = []): self
    {
        $body = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $defaultHeaders = [
            'Content-Type' => 'application/json; charset=utf-8',
            'Cache-Control' => 'no-store',
        ];

        return new self($status, array_merge($defaultHeaders, $headers), $body);
    }

    public static function error(string $code, string $message, int $status): self
    {
        return self::json([
            'error' => [
                'code' => $code,
                'message' => $message,
            ],
        ], $status);
    }

    /**
     * @param array<string, string> $headers
     */
    public static function html(string $html, int $status = 200, array $headers = []): self
    {
        $defaultHeaders = [
            'Content-Type' => 'text/html; charset=utf-8',
            'Cache-Control' => 'no-store',
        ];

        return new self($status, array_merge($defaultHeaders, $headers), $html);
    }

    /**
     * @param array<string, string> $headers
     */
    public static function text(string $text, int $status = 200, array $headers = []): self
    {
        $defaultHeaders = [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Cache-Control' => 'no-store',
        ];

        return new self($status, array_merge($defaultHeaders, $headers), $text);
    }

    public function withHeader(string $name, string $value): self
    {
        $clone = clone $this;
        $clone->headers[$name] = $value;
        return $clone;
    }

    public function withCookie(string $setCookieValue): self
    {
        $clone = clone $this;
        $clone->cookies[] = $setCookieValue;
        return $clone;
    }

    /**
     * @return list<string>
     */
    public function cookies(): array
    {
        return $this->cookies;
    }

    public function withSecurityHeaders(bool $hstsEnabled = false): self
    {
        $clone = clone $this;
        $securityHeaders = [
            'Content-Security-Policy' => "default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' data:; font-src 'self'; connect-src 'self'; worker-src 'self'; manifest-src 'self'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'; object-src 'none'",
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'same-origin',
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=(), payment=(), usb=()',
        ];

        if ($hstsEnabled) {
            $securityHeaders['Strict-Transport-Security'] = 'max-age=31536000; includeSubDomains';
        }

        foreach ($securityHeaders as $name => $value) {
            if (!array_key_exists($name, $clone->headers)) {
                $clone->headers[$name] = $value;
            }
        }

        return $clone;
    }

    public function status(): int
    {
        return $this->status;
    }

    /**
     * @return array<string, string>
     */
    public function headers(): array
    {
        return $this->headers;
    }

    public function header(string $name): ?string
    {
        foreach ($this->headers as $key => $value) {
            if (strtolower($key) === strtolower($name)) {
                return $value;
            }
        }
        return null;
    }

    public function body(): string
    {
        return $this->body;
    }

    public function send(bool $omitBody = false): void
    {
        header_remove('X-Powered-By');
        http_response_code($this->status);
        foreach ($this->headers as $name => $value) {
            header($name . ': ' . $value, true);
        }
        foreach ($this->cookies as $cookie) {
            header('Set-Cookie: ' . $cookie, false);
        }

        if (!$omitBody) {
            echo $this->body;
        }
    }
}
