<?php

declare(strict_types=1);

namespace App\Activity\Infrastructure\Doctrine;

use App\Activity\Application\Exception\LoveMemberGoneException;
use App\Activity\Application\Port\LoveKind;
use App\Activity\Application\Port\LovePortInterface;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * The love tables, one per kind, written and read in SQL only: ON CONFLICT has no DQL form, and no
 * love entity is ever managed, so none goes stale behind a statement.
 */
final readonly class LoveStore implements LovePortInterface
{
    /** Each attempt after the first needs another love of the target committed while the move waited. */
    private const int MOVE_ATTEMPTS = 3;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
    ) {
    }

    #[\Override]
    public function set(Uuid $member, LoveKind $kind, Uuid $item): void
    {
        [$table, $column] = self::table($kind);
        try {
            $this->connection()->executeStatement(
                "INSERT INTO {$table} ({$column}, user_id, loved_at) VALUES (:item, :member, :at) ON CONFLICT ({$column}, user_id) DO NOTHING",
                ['item' => $item->toString(), 'member' => $member->toString(), 'at' => $this->clock->now()],
                ['at' => Types::DATETIME_IMMUTABLE],
            );
        } catch (ForeignKeyConstraintViolationException $violation) {
            if (self::names($violation, "fk_{$table}_user_id")) {
                throw new LoveMemberGoneException($violation);
            }
            if (self::names($violation, "fk_{$table}_{$column}")) {
                throw new NotFoundException('The item to love does not exist.', previous: $violation);
            }

            throw $violation;
        }
    }

    #[\Override]
    public function unset(Uuid $member, LoveKind $kind, Uuid $item): void
    {
        [$table, $column] = self::table($kind);
        $this->connection()->executeStatement(
            "DELETE FROM {$table} WHERE {$column} = :item AND user_id = :member",
            ['item' => $item->toString(), 'member' => $member->toString()],
        );
    }

    #[\Override]
    public function lovedAt(Uuid $member, LoveKind $kind, array $items): array
    {
        if ($items === []) {
            return [];
        }
        [$table, $column] = self::table($kind);
        /** @var array<string, string> $times */
        $times = $this->connection()->fetchAllKeyValue(
            "SELECT {$column}, loved_at FROM {$table} WHERE user_id = :member AND {$column} = ANY(CAST(:items AS uuid[]))",
            [
                'member' => $member->toString(),
                // One parameter: a list of every artist can hold more than the 65,535 that a statement takes.
                'items' => '{' . implode(',', array_map(static fn (Uuid $item): string => $item->toString(), $items)) . '}',
            ],
        );

        return array_map(static fn (string $time): DateTimeImmutable => new DateTimeImmutable($time), $times);
    }

    #[\Override]
    public function page(Uuid $member, LoveKind $kind, int $offset, int $limit): array
    {
        [$table, $column] = self::table($kind);

        return $this->connection()->fetchFirstColumn(
            "SELECT {$column} FROM {$table} WHERE user_id = :member ORDER BY loved_at DESC, {$column} DESC LIMIT :limit OFFSET :offset",
            ['member' => $member->toString(), 'limit' => $limit, 'offset' => $offset],
            ['limit' => ParameterType::INTEGER, 'offset' => ParameterType::INTEGER],
        ) |> self::uuids(...);
    }

    /**
     * Points the loves of $source at $target inside the caller's transaction, before the merge
     * deletes $source. A member who loves both keeps the love of $target and its time; the others
     * keep theirs.
     *
     * The delete and the update run in a savepoint. Under READ COMMITTED the delete's snapshot
     * misses a love of $target that another session has stored and not committed; the update
     * waits for that session on the primary key and fails once it commits. Rolled back to the
     * savepoint, the move runs again, and the delete now sees the committed love.
     *
     * No statement inserts. An update that leaves user_id as it is queues no foreign-key check of
     * the member, unless this transaction changed the row before, so the move takes no lock on a
     * member's row, and an account deletion waits for the merge instead of holding that row
     * against it. An INSERT … SELECT would take FOR KEY SHARE on the row of every member it moves.
     */
    public function move(LoveKind $kind, Uuid $source, Uuid $target): void
    {
        [$table, $column] = self::table($kind);
        $ids = ['source' => $source->toString(), 'target' => $target->toString()];
        for ($attempt = 1; ; ++$attempt) {
            try {
                $this->connection()->transactional(static function (Connection $connection) use ($table, $column, $ids): void {
                    $connection->executeStatement(
                        "DELETE FROM {$table} moved WHERE moved.{$column} = :source"
                        . " AND EXISTS (SELECT 1 FROM {$table} kept WHERE kept.{$column} = :target AND kept.user_id = moved.user_id)",
                        $ids,
                    );
                    $connection->executeStatement("UPDATE {$table} SET {$column} = :target WHERE {$column} = :source", $ids);
                });

                return;
            } catch (UniqueConstraintViolationException $violation) {
                if ($attempt === self::MOVE_ATTEMPTS || !self::names($violation, "{$table}_pkey")) {
                    throw $violation;
                }
            }
        }
    }

    /**
     * Locks the loves of the items FOR UPDATE inside the caller's transaction, in item and then
     * member order, before a merge moves them: the order in which an account deletion locks one
     * member's loves of a kind (ActivityAccountDeletionLock).
     *
     * @param list<Uuid> $items
     */
    public function lock(LoveKind $kind, array $items): void
    {
        [$table, $column] = self::table($kind);
        $this->connection()->executeQuery(
            "SELECT love.{$column} FROM {$table} love WHERE love.{$column} IN (:items) ORDER BY love.{$column}, love.user_id FOR UPDATE",
            ['items' => array_map(static fn (Uuid $item): string => $item->toString(), $items)],
            ['items' => ArrayParameterType::STRING],
        )->free();
    }

    /** @return array{string, string} the kind's table and its item column */
    private static function table(LoveKind $kind): array
    {
        return match ($kind) {
            LoveKind::Song => ['song_loves', 'song_id'],
            LoveKind::Album => ['album_loves', 'album_id'],
            LoveKind::Artist => ['artist_loves', 'artist_id'],
            LoveKind::Movie => ['movie_loves', 'movie_id'],
        };
    }

    /** pdo_pgsql names the constraint only on the message's first line; the DETAIL line after it holds the row's values. */
    private static function names(DriverException $violation, string $constraint): bool
    {
        preg_match_all('/\w+/', explode("\n", $violation->getMessage(), 2)[0], $words);

        return in_array($constraint, $words[0], true);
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

    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }
}
