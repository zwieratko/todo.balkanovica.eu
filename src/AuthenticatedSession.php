<?php

declare(strict_types=1);

namespace App;

final readonly class AuthenticatedSession
{
    public function __construct(
        public int $sessionId,
        public int $userId,
        public string $username,
        public string $rawToken,
        public string $tokenHash,
        public string $csrfToken,
        public string $expiresAt,
        public bool $refreshed = false
    ) {
    }
}
