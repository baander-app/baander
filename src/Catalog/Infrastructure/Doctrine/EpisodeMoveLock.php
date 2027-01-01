<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Doctrine;

use App\Shared\Domain\Model\Uuid;
use Doctrine\DBAL\Connection;
use LogicException;

/**
 * Keeps what members write about the episodes of a series apart from a match that moves files between them or merges some.
 * One lock for the series instead of one for each episode: a write can be about two episodes, and then no order of the
 * episodes would keep it from a deadlock with the match.
 */
final readonly class EpisodeMoveLock
{
    /** Keeps the lock apart from the other advisory locks. */
    private const int SEED = 20270101230000;

    public static function share(Connection $connection, Uuid $seriesId): void
    {
        self::lock($connection, $seriesId, 'pg_advisory_xact_lock_shared');
    }

    public static function hold(Connection $connection, Uuid $seriesId): void
    {
        self::lock($connection, $seriesId, 'pg_advisory_xact_lock');
    }

    /** @param 'pg_advisory_xact_lock'|'pg_advisory_xact_lock_shared' $function */
    private static function lock(Connection $connection, Uuid $seriesId, string $function): void
    {
        if (!$connection->isTransactionActive()) {
            throw new LogicException('Lock the episodes of a series inside the transaction that writes about them.');
        }
        $connection->executeQuery(
            "SELECT {$function}(hashtextextended(:series, " . self::SEED . '))',
            ['series' => $seriesId->toString()],
        )->free();
    }
}
