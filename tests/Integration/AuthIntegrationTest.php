<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\AuthController;
use App\AuthService;
use App\Config;
use App\Db;
use App\Migrator;
use App\PurgeService;
use App\RateLimiter;
use App\Request;
use App\Response;
use App\Router;
use Tests\TestCase;

final class AuthIntegrationTest extends TestCase
{
    private function createTestDb(): Db
    {
        $host = getenv('TODO_TEST_DB_HOST');
        if (!is_string($host) || $host === '') {
            $this->skip('TODO_TEST_DB_HOST nie je nastavené.');
        }

        return new Db([
            'host' => $host,
            'port' => (int) (getenv('TODO_TEST_DB_PORT') ?: 5432),
            'dbname' => (string) (getenv('TODO_TEST_DB_NAME') ?: 'todo_dev'),
            'user' => (string) (getenv('TODO_TEST_DB_USER') ?: 'todo_dev'),
            'password' => (string) (getenv('TODO_TEST_DB_PASSWORD') ?: ''),
            'sslmode' => 'disable',
            'connect_timeout' => 3,
        ], 'test');
    }

    /**
     * Run a test callback against a fresh migrated PostgreSQL schema.
     *
     * @param callable(Db, AuthService, Router): void $callback
     */
    private function withFreshSchema(callable $callback, array $securityOverrides = []): void
    {
        $db = $this->createTestDb();
        $pdo = $db->pdo();
        $schema = 'test_auth_' . bin2hex(random_bytes(4));

        $pdo->exec('CREATE SCHEMA ' . $schema);
        try {
            $pdo->exec('SET search_path TO ' . $schema);
            $migrator = new Migrator($db, Config::appRoot() . '/migrations');
            $migrator->migrate();

            $config = new Config([
                'security' => array_merge([
                    'secure_cookies' => true,
                    'session_ttl_days' => 60,
                    'session_refresh_interval_seconds' => 3600,
                    'min_password_length' => 12,
                    'rate_limit_window_seconds' => 900,
                    'rate_limit_max_username_attempts' => 3,
                    'rate_limit_max_ip_attempts' => 5,
                    'purge_retention_days' => 30,
                ], $securityOverrides),
            ]);

            $auth = new AuthService($db, $config, RateLimiter::fromConfig($db, $config));
            $controller = new AuthController($auth);

            $router = new Router();
            $router->add('POST', '/api/login', static fn (Request $req): Response => $controller->login($req));
            $router->add('POST', '/api/logout', static fn (Request $req): Response => $controller->logout($req));
            $router->add('POST', '/api/logout-all', static fn (Request $req): Response => $controller->logoutAll($req));
            $router->add('GET', '/api/me', static fn (Request $req): Response => $controller->me($req));

            $callback($db, $auth, $router);
        } finally {
            $pdo->exec('SET search_path TO public');
            $pdo->exec('DROP SCHEMA IF EXISTS ' . $schema . ' CASCADE');
        }
    }

    private function extractCookieToken(Response $response, string $cookieName): ?string
    {
        foreach ($response->cookies() as $cookie) {
            if (preg_match('/^' . preg_quote($cookieName, '/') . '=([^;]+)/', $cookie, $matches) === 1) {
                return $matches[1];
            }
        }
        return null;
    }

    public function testLoginSessionSlidingExpirationAndLogout(): void
    {
        $this->withFreshSchema(function (Db $db, AuthService $auth, Router $router): void {
            $passA = 'test-heslo-alfa-0001';
            $auth->createUser('alice@example.org', $passA);

            // Unauthenticated /api/me -> 401
            $unauth = $router->dispatch(new Request('GET', '/api/me'));
            $this->assertSame(401, $unauth->status());

            // Login with wrong password and unknown username return identical error structure
            $badPass = $router->dispatch(new Request(
                'POST',
                '/api/login',
                ['Host' => 'todo.example.org', 'Origin' => 'https://todo.example.org', 'Content-Type' => 'application/json'],
                [],
                json_encode(['username' => 'alice@example.org', 'password' => 'nespravne-heslo-0000'], JSON_THROW_ON_ERROR),
                false,
                [],
                '198.51.100.10'
            ));
            $unknownUser = $router->dispatch(new Request(
                'POST',
                '/api/login',
                ['Host' => 'todo.example.org', 'Origin' => 'https://todo.example.org', 'Content-Type' => 'application/json'],
                [],
                json_encode(['username' => 'nobody@example.org', 'password' => 'nespravne-heslo-0000'], JSON_THROW_ON_ERROR),
                false,
                [],
                '198.51.100.11'
            ));
            $this->assertSame(401, $badPass->status());
            $this->assertSame(401, $unknownUser->status());
            $this->assertSame($badPass->body(), $unknownUser->body());

            // Valid login (case-insensitive username)
            $login = $router->dispatch(new Request(
                'POST',
                '/api/login',
                [
                    'Host' => 'todo.example.org',
                    'Origin' => 'https://todo.example.org',
                    'Content-Type' => 'application/json',
                    'User-Agent' => 'TestBrowser/1.0',
                ],
                [],
                json_encode(['username' => 'ALICE@example.org', 'password' => $passA], JSON_THROW_ON_ERROR),
                false,
                [],
                '198.51.100.10'
            ));
            $this->assertSame(200, $login->status());

            $rawToken = $this->extractCookieToken($login, AuthService::SECURE_COOKIE_NAME);
            $this->assertTrue(is_string($rawToken) && strlen($rawToken) === 64, 'Session cookie token musí mať 64 hex znakov.');

            // Verify raw token is NOT stored in DB, only its SHA-256 hash, and expiry is ~60 days
            $stored = $db->query('SELECT token_hash, EXTRACT(EPOCH FROM (expires_at - created_at)) AS ttl FROM sessions')->fetch();
            $this->assertSame(hash('sha256', (string) $rawToken), $stored['token_hash']);
            $this->assertTrue((float) $stored['ttl'] >= (59 * 86400), 'Session musí mať 60-dňovú platnosť.');

            $loginData = json_decode($login->body(), true, 16, JSON_THROW_ON_ERROR);
            $csrf = (string) $loginData['csrf_token'];

            // Simulate activity 2 hours later -> sliding refresh updates expires_at and re-sends cookie
            $db->query("UPDATE sessions SET last_used_at = now() - interval '2 hours', expires_at = now() + interval '58 days'");
            $me = $router->dispatch(new Request(
                'GET',
                '/api/me',
                ['Host' => 'todo.example.org'],
                [],
                '',
                false,
                [AuthService::SECURE_COOKIE_NAME => (string) $rawToken]
            ));
            $this->assertSame(200, $me->status());
            $this->assertTrue(count($me->cookies()) === 1, 'Sliding obnova má poslať aktualizovanú cookie.');
            $meData = json_decode($me->body(), true, 16, JSON_THROW_ON_ERROR);
            $this->assertSame('alice@example.org', $meData['user']['username']);
            $this->assertSame($csrf, $meData['csrf_token']);
            $this->assertTrue(is_string($meData['app_version']) && $meData['app_version'] !== '');
            $this->assertSame($meData['app_version'], $me->header('X-App-Version'));

            // Logout without CSRF fails with 403
            $logoutNoCsrf = $router->dispatch(new Request(
                'POST',
                '/api/logout',
                ['Host' => 'todo.example.org', 'Origin' => 'https://todo.example.org'],
                [],
                '{}',
                false,
                [AuthService::SECURE_COOKIE_NAME => (string) $rawToken]
            ));
            $this->assertSame(403, $logoutNoCsrf->status());

            // Logout with valid CSRF succeeds and invalidates the session
            $logoutOk = $router->dispatch(new Request(
                'POST',
                '/api/logout',
                [
                    'Host' => 'todo.example.org',
                    'Origin' => 'https://todo.example.org',
                    'X-CSRF-Token' => $csrf,
                ],
                [],
                '{}',
                false,
                [AuthService::SECURE_COOKIE_NAME => (string) $rawToken]
            ));
            $this->assertSame(200, $logoutOk->status());

            $meAfterLogout = $router->dispatch(new Request(
                'GET',
                '/api/me',
                ['Host' => 'todo.example.org'],
                [],
                '',
                false,
                [AuthService::SECURE_COOKIE_NAME => (string) $rawToken]
            ));
            $this->assertSame(401, $meAfterLogout->status());
        });
    }

    public function testUserIsolationBetweenUsersAndLogoutAll(): void
    {
        $this->withFreshSchema(function (Db $db, AuthService $auth, Router $router): void {
            $passA = 'test-heslo-alfa-0001';
            $passB = 'test-heslo-beta-0002';
            $auth->createUser('alice@example.org', $passA);
            $auth->createUser('bob@example.org', $passB);

            $loginCall = static function (Router $router, string $user, string $pass, string $ip): Response {
                return $router->dispatch(new Request(
                    'POST',
                    '/api/login',
                    ['Host' => 'todo.example.org', 'Origin' => 'https://todo.example.org', 'Content-Type' => 'application/json'],
                    [],
                    json_encode(['username' => $user, 'password' => $pass], JSON_THROW_ON_ERROR),
                    false,
                    [],
                    $ip
                ));
            };

            // Alice logs in on two devices, Bob on one device
            $a1 = $loginCall($router, 'alice@example.org', $passA, '198.51.100.1');
            $a2 = $loginCall($router, 'alice@example.org', $passA, '198.51.100.2');
            $b1 = $loginCall($router, 'bob@example.org', $passB, '198.51.100.3');

            $tokenA1 = (string) $this->extractCookieToken($a1, AuthService::SECURE_COOKIE_NAME);
            $tokenA2 = (string) $this->extractCookieToken($a2, AuthService::SECURE_COOKIE_NAME);
            $tokenB1 = (string) $this->extractCookieToken($b1, AuthService::SECURE_COOKIE_NAME);

            $csrfA1 = (string) json_decode($a1->body(), true, 16, JSON_THROW_ON_ERROR)['csrf_token'];

            // Alice's CSRF token must NOT work with Bob's session
            $crossCsrf = $router->dispatch(new Request(
                'POST',
                '/api/logout',
                ['Host' => 'todo.example.org', 'Origin' => 'https://todo.example.org', 'X-CSRF-Token' => $csrfA1],
                [],
                '{}',
                false,
                [AuthService::SECURE_COOKIE_NAME => $tokenB1]
            ));
            $this->assertSame(403, $crossCsrf->status());

            // Alice calls logout-all -> invalidates A1 and A2, but Bob's session B1 remains active
            $logoutAllA = $router->dispatch(new Request(
                'POST',
                '/api/logout-all',
                ['Host' => 'todo.example.org', 'Origin' => 'https://todo.example.org', 'X-CSRF-Token' => $csrfA1],
                [],
                '{}',
                false,
                [AuthService::SECURE_COOKIE_NAME => $tokenA1]
            ));
            $this->assertSame(200, $logoutAllA->status());

            $this->assertSame(401, $router->dispatch(new Request('GET', '/api/me', [], [], '', false, [AuthService::SECURE_COOKIE_NAME => $tokenA1]))->status());
            $this->assertSame(401, $router->dispatch(new Request('GET', '/api/me', [], [], '', false, [AuthService::SECURE_COOKIE_NAME => $tokenA2]))->status());

            $bobMe = $router->dispatch(new Request('GET', '/api/me', [], [], '', false, [AuthService::SECURE_COOKIE_NAME => $tokenB1]));
            $this->assertSame(200, $bobMe->status());
            $this->assertSame('bob@example.org', json_decode($bobMe->body(), true, 16, JSON_THROW_ON_ERROR)['user']['username']);

            // Resetting Alice's password does not touch Bob's session
            $newPassA = 'test-heslo-nove-0003';
            $this->assertTrue($auth->resetPassword('alice@example.org', $newPassA, true));
            $this->assertSame(200, $router->dispatch(new Request('GET', '/api/me', [], [], '', false, [AuthService::SECURE_COOKIE_NAME => $tokenB1]))->status());
            $this->assertSame(200, $loginCall($router, 'alice@example.org', $newPassA, '198.51.100.4')->status());
        });
    }

    public function testRateLimitingByUsernameAndByIp(): void
    {
        $this->withFreshSchema(function (Db $db, AuthService $auth, Router $router): void {
            $auth->createUser('target@example.org', 'test-heslo-ciele-001');

            $tryLogin = static function (Router $router, string $user, string $pass, string $ip): Response {
                return $router->dispatch(new Request(
                    'POST',
                    '/api/login',
                    ['Host' => 'todo.example.org', 'Origin' => 'https://todo.example.org', 'Content-Type' => 'application/json'],
                    [],
                    json_encode(['username' => $user, 'password' => $pass], JSON_THROW_ON_ERROR),
                    false,
                    [],
                    $ip
                ));
            };

            // 3 failed attempts for same username from different IPs -> 4th is 429
            $this->assertSame(401, $tryLogin($router, 'target@example.org', 'zle-heslo-000001', '198.51.100.21')->status());
            $this->assertSame(401, $tryLogin($router, 'target@example.org', 'zle-heslo-000002', '198.51.100.22')->status());
            $this->assertSame(401, $tryLogin($router, 'target@example.org', 'zle-heslo-000003', '198.51.100.23')->status());

            $blockedUser = $tryLogin($router, 'target@example.org', 'test-heslo-ciele-001', '198.51.100.24');
            $this->assertSame(429, $blockedUser->status());
            $this->assertTrue((int) $blockedUser->header('Retry-After') >= 1);

            // 5 failed attempts from one IP across different usernames -> 6th is 429
            for ($i = 1; $i <= 5; $i++) {
                $res = $tryLogin($router, "spray{$i}@example.org", 'zle-heslo-000000', '203.0.113.55');
                $this->assertSame(401, $res->status());
            }
            $blockedIp = $tryLogin($router, 'fresh@example.org', 'zle-heslo-000000', '203.0.113.55');
            $this->assertSame(429, $blockedIp->status());
            $this->assertContains('"rate_limited"', $blockedIp->body());
        });
    }

    public function testPurgeServiceDeletesOnlyExpiredAndOldSoftDeletedRows(): void
    {
        $this->withFreshSchema(function (Db $db, AuthService $auth): void {
            $user = $auth->createUser('purge@example.org', 'test-heslo-purge-001');
            $uid = $user['id'];

            // Active and expired sessions
            $db->query(
                "INSERT INTO sessions (user_id, token_hash, expires_at) VALUES
                 (:u1, :h1, now() - interval '1 day'),
                 (:u2, :h2, now() + interval '10 days')",
                [':u1' => $uid, ':h1' => str_repeat('e', 64), ':u2' => $uid, ':h2' => str_repeat('a', 64)]
            );

            // Old and recent login attempts
            $db->query(
                "INSERT INTO login_attempts (ip, username, attempted_at, success) VALUES
                 ('198.51.100.1', 'purge@example.org', now() - interval '35 days', false),
                 ('198.51.100.1', 'purge@example.org', now() - interval '1 day', false)"
            );

            // Lists & tasks: old soft-deleted vs recent soft-deleted vs active
            $oldListId = (int) $db->query(
                "INSERT INTO lists (user_id, name, position, deleted_at) VALUES (:u, 'Stary', 1.0, now() - interval '40 days') RETURNING id",
                [':u' => $uid]
            )->fetchColumn();
            $activeListId = (int) $db->query(
                "INSERT INTO lists (user_id, name, position) VALUES (:u, 'Aktivny', 2.0) RETURNING id",
                [':u' => $uid]
            )->fetchColumn();

            $db->query(
                "INSERT INTO tasks (list_id, title, position, deleted_at) VALUES
                 (:l1, 'Stara uloha', 1.0, now() - interval '35 days'),
                 (:l2, 'Cerstvo zmazana', 2.0, now() - interval '5 days'),
                 (:l3, 'Aktivna uloha', 3.0, NULL)",
                [':l1' => $activeListId, ':l2' => $activeListId, ':l3' => $activeListId]
            );
            // Task inside old soft-deleted list
            $db->query(
                "INSERT INTO tasks (list_id, title, position) VALUES (:l, 'V starom zozname', 1.0)",
                [':l' => $oldListId]
            );

            $stats = (new PurgeService($db, 30))->purge();
            $this->assertSame(1, $stats['sessions']);
            $this->assertSame(1, $stats['login_attempts']);
            $this->assertSame(1, $stats['tasks']);
            $this->assertSame(1, $stats['lists']);

            $this->assertSame(1, (int) $db->query('SELECT count(*) FROM sessions')->fetchColumn());
            $this->assertSame(1, (int) $db->query('SELECT count(*) FROM login_attempts')->fetchColumn());
            $this->assertSame(1, (int) $db->query('SELECT count(*) FROM lists')->fetchColumn());
            $this->assertSame(2, (int) $db->query('SELECT count(*) FROM tasks')->fetchColumn());
        });
    }
}
