<?php

declare(strict_types=1);

namespace App;

final class AuthService
{
    public const string SECURE_COOKIE_NAME = '__Host-todo_session';
    public const string INSECURE_COOKIE_NAME = 'todo_session';

    private Db $db;
    private Config $config;
    private RateLimiter $rateLimiter;
    private ?Logger $logger;

    public function __construct(
        Db $db,
        Config $config,
        ?RateLimiter $rateLimiter = null,
        ?Logger $logger = null
    ) {
        $this->db = $db;
        $this->config = $config;
        $this->rateLimiter = $rateLimiter ?? RateLimiter::fromConfig($db, $config);
        $this->logger = $logger;
    }

    public static function normalizeUsername(string $username): string
    {
        return mb_strtolower(trim($username), 'UTF-8');
    }

    public static function validateUsername(string $username): string
    {
        $normalized = self::normalizeUsername($username);
        $len = mb_strlen($normalized, 'UTF-8');
        if ($len < 1 || $len > 100) {
            throw new \InvalidArgumentException('Používateľské meno musí mať 1 až 100 znakov.');
        }
        if (preg_match('/[\x00-\x1F\x7F]/u', $normalized) === 1) {
            throw new \InvalidArgumentException('Používateľské meno obsahuje nepovolené znaky.');
        }

        return $normalized;
    }

    public function cookieName(): string
    {
        return $this->config->secureCookies()
            ? self::SECURE_COOKIE_NAME
            : self::INSECURE_COOKIE_NAME;
    }

    public function formatSessionCookie(string $rawToken): string
    {
        $ttl = $this->config->sessionTtlSeconds();
        $parts = [
            $this->cookieName() . '=' . $rawToken,
            'Path=/',
            'Max-Age=' . $ttl,
            'HttpOnly',
            'SameSite=Lax',
        ];
        if ($this->config->secureCookies()) {
            $parts[] = 'Secure';
        }

        return implode('; ', $parts);
    }

    public function formatClearCookie(): string
    {
        $parts = [
            $this->cookieName() . '=',
            'Path=/',
            'Max-Age=0',
            'Expires=Thu, 01 Jan 1970 00:00:00 GMT',
            'HttpOnly',
            'SameSite=Lax',
        ];
        if ($this->config->secureCookies()) {
            $parts[] = 'Secure';
        }

        return implode('; ', $parts);
    }

    /**
     * Create a new user account (intended for CLI administration only).
     *
     * @return array{id: int, username: string}
     */
    public function createUser(string $username, string $password): array
    {
        $normalized = self::validateUsername($username);
        $hash = Password::hash($password, $this->config->minPasswordLength());

        $stmt = $this->db->query(
            'INSERT INTO users (username, password_hash) VALUES (:username, :hash) RETURNING id, username',
            [
                ':username' => $normalized,
                ':hash' => $hash,
            ]
        );

        $row = $stmt->fetch();
        if (!is_array($row)) {
            throw new \RuntimeException('Nepodarilo sa vytvoriť používateľa.');
        }

        return [
            'id' => (int) $row['id'],
            'username' => (string) $row['username'],
        ];
    }

    /**
     * Reset a user's password and revoke all existing sessions (intended for CLI administration only).
     */
    public function resetPassword(string $username, string $newPassword, bool $revokeSessions = true): bool
    {
        $normalized = self::validateUsername($username);
        $hash = Password::hash($newPassword, $this->config->minPasswordLength());

        return $this->db->transaction(static function (Db $db) use ($normalized, $hash, $revokeSessions): bool {
            $stmt = $db->query(
                'UPDATE users SET password_hash = :hash WHERE username = :username RETURNING id',
                [
                    ':hash' => $hash,
                    ':username' => $normalized,
                ]
            );
            $userId = $stmt->fetchColumn();
            if ($userId === false) {
                return false;
            }

            if ($revokeSessions) {
                $db->query('DELETE FROM sessions WHERE user_id = :uid', [':uid' => (int) $userId]);
            }

            return true;
        });
    }

    /**
     * @return array{session: AuthenticatedSession|null, rate_limited: bool, retry_after: int}
     */
    public function attemptLogin(string $username, string $password, string $ip, string $userAgent): array
    {
        $normalized = self::normalizeUsername($username);

        if ($this->rateLimiter->isBlocked($ip, $normalized)) {
            $retryAfter = $this->rateLimiter->retryAfterSeconds($ip, $normalized);
            $this->logger?->warning('Login rate limited', [
                'ip' => $ip,
                'username' => $normalized,
                'retry_after' => $retryAfter,
            ]);

            return [
                'session' => null,
                'rate_limited' => true,
                'retry_after' => $retryAfter,
            ];
        }

        $userRow = null;
        if ($normalized !== '') {
            $stmt = $this->db->query(
                'SELECT id, username, password_hash FROM users WHERE username = :username',
                [':username' => $normalized]
            );
            $fetched = $stmt->fetch();
            if (is_array($fetched)) {
                $userRow = $fetched;
            }
        }

        // Always execute password_verify to keep response timing consistent for unknown usernames.
        $hashToCheck = is_array($userRow) ? (string) $userRow['password_hash'] : Password::dummyHash();
        $passwordValid = Password::verify($password, $hashToCheck);

        if (!is_array($userRow) || !$passwordValid) {
            $this->rateLimiter->record($ip, $normalized, false);
            $this->logger?->info('Login failed', [
                'ip' => $ip,
                'username' => $normalized,
            ]);

            return [
                'session' => null,
                'rate_limited' => false,
                'retry_after' => 0,
            ];
        }

        $userId = (int) $userRow['id'];
        $canonicalUsername = (string) $userRow['username'];

        if (Password::needsRehash((string) $userRow['password_hash'])) {
            $rehashed = Password::hash($password, $this->config->minPasswordLength());
            $this->db->query(
                'UPDATE users SET password_hash = :hash WHERE id = :id',
                [':hash' => $rehashed, ':id' => $userId]
            );
        }

        $this->rateLimiter->record($ip, $canonicalUsername, true);
        $session = $this->createSession($userId, $canonicalUsername, $userAgent);
        $this->logger?->info('Login succeeded', [
            'user_id' => $userId,
            'ip' => $ip,
        ]);

        return [
            'session' => $session,
            'rate_limited' => false,
            'retry_after' => 0,
        ];
    }

    public function createSession(int $userId, string $username, string $userAgent = ''): AuthenticatedSession
    {
        $rawToken = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $rawToken);
        $ttl = $this->config->sessionTtlSeconds();

        $stmt = $this->db->query(
            'INSERT INTO sessions (user_id, token_hash, expires_at, user_agent)
             VALUES (:uid, :token_hash, now() + make_interval(secs => :ttl), :ua)
             RETURNING id, expires_at',
            [
                ':uid' => $userId,
                ':token_hash' => $tokenHash,
                ':ttl' => $ttl,
                ':ua' => mb_substr($userAgent, 0, 512),
            ]
        );

        $row = $stmt->fetch();
        if (!is_array($row)) {
            throw new \RuntimeException('Nepodarilo sa vytvoriť session.');
        }

        return new AuthenticatedSession(
            (int) $row['id'],
            $userId,
            $username,
            $rawToken,
            $tokenHash,
            Csrf::tokenForRawSessionToken($rawToken),
            (string) $row['expires_at'],
            true
        );
    }

    public function authenticate(Request $request): ?AuthenticatedSession
    {
        $rawToken = $request->cookie($this->cookieName());
        if ($rawToken === null || !preg_match('/^[a-f0-9]{64}$/', $rawToken)) {
            return null;
        }

        $tokenHash = hash('sha256', $rawToken);
        $stmt = $this->db->query(
            'SELECT s.id, s.user_id, s.token_hash, s.last_used_at, s.expires_at,
                    EXTRACT(EPOCH FROM (now() - s.last_used_at)) AS idle_seconds,
                    u.username
             FROM sessions s
             JOIN users u ON u.id = s.user_id
             WHERE s.token_hash = :token_hash
               AND s.expires_at > now()',
            [':token_hash' => $tokenHash]
        );

        $row = $stmt->fetch();
        if (!is_array($row)) {
            return null;
        }

        $sessionId = (int) $row['id'];
        $userId = (int) $row['user_id'];
        $username = (string) $row['username'];
        $expiresAt = (string) $row['expires_at'];
        $idleSeconds = (float) ($row['idle_seconds'] ?? 0);

        $refreshed = false;
        if ($idleSeconds >= $this->config->sessionRefreshIntervalSeconds()) {
            $ttl = $this->config->sessionTtlSeconds();
            $updateStmt = $this->db->query(
                'UPDATE sessions
                 SET last_used_at = now(),
                     expires_at = now() + make_interval(secs => :ttl)
                 WHERE id = :id AND user_id = :uid
                 RETURNING expires_at',
                [
                    ':ttl' => $ttl,
                    ':id' => $sessionId,
                    ':uid' => $userId,
                ]
            );
            $newExpires = $updateStmt->fetchColumn();
            if (is_string($newExpires)) {
                $expiresAt = $newExpires;
                $refreshed = true;
            }
        }

        return new AuthenticatedSession(
            $sessionId,
            $userId,
            $username,
            $rawToken,
            $tokenHash,
            Csrf::tokenForRawSessionToken($rawToken),
            $expiresAt,
            $refreshed
        );
    }

    public function requireAuthenticated(Request $request): AuthenticatedSession
    {
        $session = $this->authenticate($request);
        if (!$session instanceof AuthenticatedSession) {
            throw new HttpException(401, 'unauthorized', I18n::t('error.unauthorized'));
        }

        return $session;
    }

    /**
     * Require Origin/Host check, valid session, and matching X-CSRF-Token header for state-changing endpoints.
     */
    public function requireMutationAuth(Request $request): AuthenticatedSession
    {
        Csrf::verifyOrigin($request);
        $session = $this->requireAuthenticated($request);

        $providedToken = $request->header('x-csrf-token');
        if (!Csrf::verifyToken($session->csrfToken, $providedToken)) {
            throw new HttpException(403, 'csrf_invalid', I18n::t('error.csrf_invalid'));
        }

        return $session;
    }

    public function logout(AuthenticatedSession $session): void
    {
        $this->db->query(
            'DELETE FROM sessions WHERE id = :id AND user_id = :uid',
            [
                ':id' => $session->sessionId,
                ':uid' => $session->userId,
            ]
        );
    }

    public function logoutAll(AuthenticatedSession $session): int
    {
        $stmt = $this->db->query(
            'DELETE FROM sessions WHERE user_id = :uid',
            [':uid' => $session->userId]
        );
        return $stmt->rowCount();
    }

    public function attachRefreshedCookie(Response $response, AuthenticatedSession $session): Response
    {
        $response = $response->withHeader('X-App-Version', AppVersion::current());
        if ($session->refreshed) {
            return $response->withCookie($this->formatSessionCookie($session->rawToken));
        }

        return $response;
    }
}
