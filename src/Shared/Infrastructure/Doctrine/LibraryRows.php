<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Doctrine;

use App\Shared\Domain\Model\Uuid;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * Locks and deletes the titles of a library in parts. SQL, so that no title is loaded; a title that the unit
 * of work holds already goes stale, as its members' rows do behind the cascades.
 */
final readonly class LibraryRows
{
    /** @param string $table a table with the columns id and library_id, and an index that the latter leads */
    public function __construct(
        private Connection $connection,
        private string $table,
        private int $most,
    ) {
    }

    /** @return (\Closure(): void)|null deletes the next titles, which are locked; null when there are none */
    public function lockSome(Uuid $libraryId): ?\Closure
    {
        $some = $this->some($libraryId);
        if ($some === []) {
            return null;
        }
        $some = $this->lock($some);

        return fn () => $this->delete($some);
    }

    /** @return list<Uuid> read without a lock */
    public function some(Uuid $libraryId): array
    {
        return $this->connection->fetchFirstColumn(
            "SELECT id FROM {$this->table} WHERE library_id = :library LIMIT {$this->most}",
            ['library' => $libraryId->toString()],
        ) |> self::uuids(...);
    }

    /**
     * @param list<Uuid> $ids
     *
     * @return list<Uuid> those that still exist, held FOR UPDATE and locked in ID order
     */
    public function lock(array $ids): array
    {
        return $this->connection->fetchFirstColumn(
            "SELECT id FROM {$this->table} WHERE id IN (:ids) ORDER BY id FOR UPDATE",
            ['ids' => array_map(strval(...), $ids)],
            ['ids' => ArrayParameterType::STRING],
        ) |> self::uuids(...);
    }

    /** @param list<Uuid> $ids */
    public function delete(array $ids): void
    {
        $this->connection->executeStatement(
            "DELETE FROM {$this->table} WHERE id IN (:ids)",
            ['ids' => array_map(strval(...), $ids)],
            ['ids' => ArrayParameterType::STRING],
        );
    }

    /**
     * @param list<mixed> $ids
     *
     * @return list<Uuid>
     */
    private static function uuids(array $ids): array
    {
        return array_map(static fn (mixed $id): Uuid => Uuid::fromString((string) $id), $ids);
    }
}
