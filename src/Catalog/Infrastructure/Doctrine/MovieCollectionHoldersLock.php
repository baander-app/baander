<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Doctrine;

use App\Shared\Application\Port\DeletedTitles;
use App\Shared\Application\Port\TitleHoldersLockInterface;
use App\Shared\Domain\Model\Uuid;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use LogicException;

/**
 * Locks the members' collections that list one of the movies, in ID order: a change holds its collection and
 * then writes the entries of several movies.
 *
 * SQL because DQL has no FOR NO KEY UPDATE.
 */
final readonly class MovieCollectionHoldersLock implements TitleHoldersLockInterface
{
    public function __construct(private Connection $connection)
    {
    }

    #[\Override]
    public function lockHolders(DeletedTitles $titles): void
    {
        if (!$this->connection->isTransactionActive()) {
            throw new LogicException('Lock the collections of a movie inside the transaction that deletes it.');
        }
        if ($titles->movies === []) {
            return;
        }

        $this->connection->executeQuery(
            <<<'SQL'
                SELECT collection.id FROM personal_movie_collections collection
                WHERE collection.id IN (SELECT item.collection_id FROM personal_movie_collection_items item WHERE item.movie_id IN (:movies))
                ORDER BY collection.id
                FOR NO KEY UPDATE OF collection
                SQL,
            ['movies' => array_map(static fn (Uuid $movie): string => $movie->toString(), $titles->movies)],
            ['movies' => ArrayParameterType::STRING],
        )->free();
    }
}
