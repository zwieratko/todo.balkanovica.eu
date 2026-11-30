<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Response;
use Tests\TestCase;

final class ResponseTest extends TestCase
{
    public function testJsonResponseSetsNoStoreAndUtf8ContentType(): void
    {
        $res = Response::json(['text' => 'Ahoj svet!'], 201);
        $this->assertSame(201, $res->status());
        $this->assertSame('application/json; charset=utf-8', $res->header('Content-Type'));
        $this->assertSame('no-store', $res->header('Cache-Control'));
        $this->assertSame('{"text":"Ahoj svet!"}', $res->body());
    }

    public function testSecurityHeadersWithoutAndWithHsts(): void
    {
        $withoutHsts = Response::html('<p>ok</p>')->withSecurityHeaders(false);
        $this->assertContains("default-src 'self'", (string) $withoutHsts->header('Content-Security-Policy'));
        $this->assertContains("frame-ancestors 'none'", (string) $withoutHsts->header('Content-Security-Policy'));
        $this->assertSame('nosniff', $withoutHsts->header('X-Content-Type-Options'));
        $this->assertSame('same-origin', $withoutHsts->header('Referrer-Policy'));
        $this->assertTrue($withoutHsts->header('Permissions-Policy') !== null);
        $this->assertSame(null, $withoutHsts->header('Strict-Transport-Security'));

        $withHsts = Response::html('<p>ok</p>')->withSecurityHeaders(true);
        $this->assertContains('max-age=31536000', (string) $withHsts->header('Strict-Transport-Security'));
    }
}
