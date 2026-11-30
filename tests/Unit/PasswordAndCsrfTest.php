<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\AuthService;
use App\Config;
use App\Csrf;
use App\Db;
use App\HttpException;
use App\Password;
use App\Request;
use Tests\TestCase;

final class PasswordAndCsrfTest extends TestCase
{
    public function testPasswordMinLengthAndHashing(): void
    {
        $this->assertThrows(\InvalidArgumentException::class, static function (): void {
            Password::hash('kratke12345');
        });

        $sample = 'test-heslo-dlhe-0001';
        $hash = Password::hash($sample);

        $this->assertTrue(Password::verify($sample, $hash));
        $this->assertFalse(Password::verify('test-heslo-ine-0002', $hash));
        $this->assertFalse(Password::verify($sample, Password::dummyHash()));
    }

    public function testCsrfTokenBoundToSessionToken(): void
    {
        $rawA = str_repeat('a', 64);
        $rawB = str_repeat('b', 64);

        $csrfA = Csrf::tokenForRawSessionToken($rawA);
        $csrfB = Csrf::tokenForRawSessionToken($rawB);

        $this->assertTrue(Csrf::verifyToken($csrfA, $csrfA));
        $this->assertFalse(Csrf::verifyToken($csrfA, $csrfB));
        $this->assertFalse(Csrf::verifyToken($csrfA, null));
        $this->assertFalse(Csrf::verifyToken($csrfA, ''));
    }

    public function testOriginVerificationAcceptsSameOriginAndRejectsCrossOrigin(): void
    {
        $sameOrigin = new Request('POST', '/api/logout', [
            'Host' => 'todo.example.org',
            'Origin' => 'https://todo.example.org',
            'Sec-Fetch-Site' => 'same-origin',
        ]);
        Csrf::verifyOrigin($sameOrigin);

        $sameOriginWithPort = new Request('POST', '/api/logout', [
            'Host' => 'localhost:8080',
            'Origin' => 'http://localhost:8080',
        ]);
        Csrf::verifyOrigin($sameOriginWithPort);

        $evilOrigin = new Request('POST', '/api/logout', [
            'Host' => 'todo.example.org',
            'Origin' => 'https://evil.example.net',
        ]);
        $this->assertThrows(HttpException::class, static fn () => Csrf::verifyOrigin($evilOrigin));

        $nullOrigin = new Request('POST', '/api/logout', [
            'Host' => 'todo.example.org',
            'Origin' => 'null',
        ]);
        $this->assertThrows(HttpException::class, static fn () => Csrf::verifyOrigin($nullOrigin));

        $evilReferer = new Request('POST', '/api/logout', [
            'Host' => 'todo.example.org',
            'Referer' => 'https://evil.example.net/attack',
        ]);
        $this->assertThrows(HttpException::class, static fn () => Csrf::verifyOrigin($evilReferer));

        $crossSiteFetch = new Request('POST', '/api/logout', [
            'Host' => 'todo.example.org',
            'Sec-Fetch-Site' => 'cross-site',
        ]);
        $this->assertThrows(HttpException::class, static fn () => Csrf::verifyOrigin($crossSiteFetch));
    }

    public function testSessionCookieAttributesMeetHostPrefixRequirements(): void
    {
        $config = new Config(['security' => ['secure_cookies' => true, 'session_ttl_days' => 60]]);
        $auth = new AuthService(new Db([], 'test'), $config);

        $cookie = $auth->formatSessionCookie(str_repeat('1', 64));
        $this->assertContains('__Host-todo_session=', $cookie);
        $this->assertContains('Path=/', $cookie);
        $this->assertContains('Max-Age=5184000', $cookie);
        $this->assertContains('HttpOnly', $cookie);
        $this->assertContains('SameSite=Lax', $cookie);
        $this->assertContains('Secure', $cookie);
        $this->assertNotContains('Domain=', $cookie);

        $clear = $auth->formatClearCookie();
        $this->assertContains('__Host-todo_session=;', $clear);
        $this->assertContains('Max-Age=0', $clear);
        $this->assertContains('Secure', $clear);
    }
}
