<?php

declare(strict_types=1);

namespace App;

final class RateLimiter
{
    private Db $db;
    private int $windowSeconds;
    private int $maxUsernameAttempts;
    private int $maxIpAttempts;

    public function __construct(
        Db $db,
        int $windowSeconds = 900,
        int $maxUsernameAttempts = 5,
        int $maxIpAttempts = 15
    ) {
        $this->db = $db;
        $this->windowSeconds = max(1, $windowSeconds);
        $this->maxUsernameAttempts = max(1, $maxUsernameAttempts);
        $this->maxIpAttempts = max(1, $maxIpAttempts);
    }

    public static function fromConfig(Db $db, Config $config): self
    {
        return new self(
            $db,
            $config->rateLimitWindowSeconds(),
            $config->rateLimitMaxUsernameAttempts(),
            $config->rateLimitMaxIpAttempts()
        );
    }

    public function isBlocked(string $ip, string $username): bool
    {
        $stmt = $this->db->query(
            'SELECT
                COUNT(*) FILTER (WHERE ip = :ip) AS ip_failures,
                COUNT(*) FILTER (WHERE username = :username) AS user_failures
             FROM login_attempts
             WHERE success = false
               AND attempted_at >= now() - make_interval(secs => :window)
               AND (ip = :ip_filter OR username = :user_filter)',
            [
                ':ip' => $ip,
                ':username' => $username,
                ':window' => $this->windowSeconds,
                ':ip_filter' => $ip,
                ':user_filter' => $username,
            ]
        );

        $row = $stmt->fetch();
        if (!is_array($row)) {
            return false;
        }

        $ipFailures = (int) ($row['ip_failures'] ?? 0);
        $userFailures = (int) ($row['user_failures'] ?? 0);

        return $ipFailures >= $this->maxIpAttempts || $userFailures >= $this->maxUsernameAttempts;
    }

    public function retryAfterSeconds(string $ip, string $username): int
    {
        $stmt = $this->db->query(
            'SELECT EXTRACT(EPOCH FROM (MIN(attempted_at) + make_interval(secs => :window) - now())) AS wait_secs
             FROM login_attempts
             WHERE success = false
               AND attempted_at >= now() - make_interval(secs => :window_filter)
               AND (ip = :ip OR username = :username)',
            [
                ':window' => $this->windowSeconds,
                ':window_filter' => $this->windowSeconds,
                ':ip' => $ip,
                ':username' => $username,
            ]
        );

        $wait = $stmt->fetchColumn();
        if ($wait === false || $wait === null) {
            return $this->windowSeconds;
        }

        return max(1, min($this->windowSeconds, (int) ceil((float) $wait)));
    }

    public function record(string $ip, string $username, bool $success): void
    {
        $this->db->query(
            'INSERT INTO login_attempts (ip, username, success) VALUES (:ip, :username, :success)',
            [
                ':ip' => mb_substr($ip, 0, 64),
                ':username' => mb_substr($username, 0, 100),
                ':success' => $success ? 'true' : 'false',
            ]
        );
    }
}
