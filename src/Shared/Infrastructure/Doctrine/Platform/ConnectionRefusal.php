<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Doctrine\Platform;

use Doctrine\DBAL\Exception;

/**
 * Tells a server that refuses a connection for good from one that does not answer yet. libpq
 * reports both with SQLSTATE 08006 (a stopped server, a wrong password), so the text of the server
 * or the pooler is the only difference. The images run both with English messages.
 */
enum ConnectionRefusal: string
{
    case Password = 'password';
    case Database = 'database';
    case Role = 'role';
    case Address = 'address';

    public static function of(\Throwable $error): ?self
    {
        if (!$error instanceof Exception) {
            return null;
        }
        $message = $error->getMessage();

        return array_find(self::cases(), static fn (self $refusal): bool => preg_match($refusal->pattern(), $message) === 1);
    }

    /** PostgreSQL's words, then the pooler's. */
    private function pattern(): string
    {
        return match ($this) {
            self::Password => '/FATAL:\s+(?:password authentication failed|SASL authentication failed)/',
            self::Database => '/FATAL:\s+(?:database "[^"]*" does not exist|no such database)/',
            self::Role => '/FATAL:\s+role "[^"]*" (?:does not exist|is not permitted to log in)/',
            self::Address => '/FATAL:\s+no pg_hba\.conf entry/',
        };
    }
}
