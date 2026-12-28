<?php

declare(strict_types=1);

namespace App\Tests\Fixtures;

/**
 * Password hashes for accounts of tests. The default cost of bcrypt takes a fifth of a second, which
 * every test with an account would spend on a password that nobody attacks.
 */
final class QuickPassword
{
    private const int LOWEST_COST = 4;

    public static function hash(string $password): string
    {
        return password_hash($password, PASSWORD_BCRYPT, ['cost' => self::LOWEST_COST]);
    }
}
