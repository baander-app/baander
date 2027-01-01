<?php

declare(strict_types=1);

namespace App\SpokenAudio\Infrastructure\Doctrine;

use App\Shared\Domain\Model\Uuid;
use Doctrine\DBAL\Connection;
use LogicException;

/** Holds back the other writers of what a library of audiobooks or podcasts holds. */
final readonly class LibraryLock
{
    /** Keeps the lock apart from the other advisory locks. */
    private const int SEED = 20261230000000;

    public static function hold(Connection $connection, Uuid $libraryId): void
    {
        self::lock($connection, $libraryId, 'pg_advisory_xact_lock');
    }

    /** For a writer that changes one title, which it holds besides. */
    public static function share(Connection $connection, Uuid $libraryId): void
    {
        self::lock($connection, $libraryId, 'pg_advisory_xact_lock_shared');
    }

    /** @param 'pg_advisory_xact_lock'|'pg_advisory_xact_lock_shared' $function */
    private static function lock(Connection $connection, Uuid $libraryId, string $function): void
    {
        if (!$connection->isTransactionActive()) {
            throw new LogicException('Lock the titles of a library inside the transaction that writes them.');
        }
        // Before any row below the library: a deletion of the library holds its row while the cascades
        // wait for them, and this writer's foreign-key checks would then wait for the deletion.
        $connection->executeQuery('SELECT 1 FROM libraries WHERE id = :library FOR KEY SHARE', ['library' => $libraryId->toString()])->free();
        // SQL because DQL has no advisory lock. A title that does not exist yet has no row to lock, and
        // what makes files one title is no key a unique index could hold.
        $connection->executeQuery(
            "SELECT {$function}(hashtextextended(:library, " . self::SEED . '))',
            ['library' => $libraryId->toString()],
        )->free();
    }
}
