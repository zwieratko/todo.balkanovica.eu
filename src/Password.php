<?php

declare(strict_types=1);

namespace App;

final class Password
{
    public const int MAX_LENGTH = 256;

    private static ?string $cachedDummyHash = null;

    public static function algorithm(): string|int
    {
        return defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
    }

    public static function validate(string $password, int $minLength = 12): void
    {
        $length = mb_strlen($password, 'UTF-8');
        if ($length < $minLength) {
            throw new \InvalidArgumentException(
                sprintf('Heslo musí mať aspoň %d znakov.', $minLength)
            );
        }
        if ($length > self::MAX_LENGTH) {
            throw new \InvalidArgumentException(
                sprintf('Heslo môže mať najviac %d znakov.', self::MAX_LENGTH)
            );
        }
    }

    public static function hash(string $password, int $minLength = 12): string
    {
        self::validate($password, $minLength);
        return password_hash($password, self::algorithm());
    }

    public static function verify(string $password, string $hash): bool
    {
        if (mb_strlen($password, 'UTF-8') > self::MAX_LENGTH) {
            return false;
        }
        return password_verify($password, $hash);
    }

    public static function needsRehash(string $hash): bool
    {
        return password_needs_rehash($hash, self::algorithm());
    }

    /**
     * Valid hash of the active algorithm used to equalize timing when a username does not exist.
     */
    public static function dummyHash(): string
    {
        if (self::$cachedDummyHash === null) {
            self::$cachedDummyHash = password_hash('dummy-timing-equalization-value', self::algorithm());
        }
        return self::$cachedDummyHash;
    }
}
