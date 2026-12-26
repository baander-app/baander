<?php

declare(strict_types=1);

namespace App\Activity\Infrastructure\Doctrine;

use App\Activity\Application\Exception\MemberGoneException;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Domain\Model\Uuid;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;

/**
 * A table that holds at most one row per catalog item and member, the loves or the ratings of one
 * kind: its primary key is the item column and then user_id, and both cascade. Written and read in
 * SQL only: ON CONFLICT has no DQL form, and no row is ever a managed entity, so none goes stale
 * behind a statement.
 */
final readonly class MemberItemTable
{
    /** Each attempt after the first needs another row of the target committed while the move waited. */
    private const int MOVE_ATTEMPTS = 3;

    public function __construct(
        private Connection $connection,
        public string $name,
        public string $itemColumn,
    ) {
    }

    /**
     * @param array<string, mixed>  $values     by column
     * @param array<string, string> $types      DBAL types, by column
     * @param string                $onConflict what happens when the member has a row of the item already
     *
     * @throws NotFoundException   when the item does not exist
     * @throws MemberGoneException when the member does not exist
     */
    public function store(Uuid $member, Uuid $item, array $values, array $types, string $onConflict): void
    {
        $columns = [$this->itemColumn, 'user_id', ...array_keys($values)];
        try {
            $this->connection->executeStatement(
                sprintf(
                    'INSERT INTO %s (%s) VALUES (:%s) ON CONFLICT (%s, user_id) %s',
                    $this->name,
                    implode(', ', $columns),
                    implode(', :', $columns),
                    $this->itemColumn,
                    $onConflict,
                ),
                [$this->itemColumn => $item->toString(), 'user_id' => $member->toString(), ...$values],
                $types,
            );
        } catch (ForeignKeyConstraintViolationException $violation) {
            if (self::names($violation, "fk_{$this->name}_user_id")) {
                throw new MemberGoneException($violation);
            }
            if (self::names($violation, "fk_{$this->name}_{$this->itemColumn}")) {
                throw new NotFoundException('The item does not exist.', previous: $violation);
            }

            throw $violation;
        }
    }

    public function remove(Uuid $member, Uuid $item): void
    {
        $this->connection->executeStatement(
            "DELETE FROM {$this->name} WHERE {$this->itemColumn} = :item AND user_id = :member",
            ['item' => $item->toString(), 'member' => $member->toString()],
        );
    }

    /**
     * @param list<Uuid> $items
     *
     * @return array<string, mixed> the column of the member's row of each of the items that has one, by item ID
     */
    public function values(Uuid $member, array $items, string $column): array
    {
        if ($items === []) {
            return [];
        }

        return $this->connection->fetchAllKeyValue(
            "SELECT {$this->itemColumn}, {$column} FROM {$this->name} WHERE user_id = :member AND {$this->itemColumn} = ANY(CAST(:items AS uuid[]))",
            [
                'member' => $member->toString(),
                // One parameter: a list of every artist can hold more than the 65,535 that a statement takes.
                'items' => '{' . implode(',', array_map(static fn (Uuid $item): string => $item->toString(), $items)) . '}',
            ],
        );
    }

    /**
     * Points the rows of $source at $target inside the caller's transaction, before the merge
     * deletes $source. A member with a row of both keeps the one of $target; the others keep theirs.
     *
     * The delete and the update run in a savepoint. Under READ COMMITTED the delete's snapshot
     * misses a row of $target that another session has stored and not committed; the update waits
     * for that session on the primary key and fails once it commits. Rolled back to the savepoint,
     * the move runs again, and the delete now sees the committed row.
     *
     * No statement inserts. An update that leaves user_id as it is queues no foreign-key check of
     * the member, unless this transaction changed the row before, so the move takes no lock on a
     * member's row, and an account deletion waits for the merge instead of holding that row
     * against it. An INSERT … SELECT would take FOR KEY SHARE on the row of every member it moves.
     */
    public function move(Uuid $source, Uuid $target): void
    {
        $ids = ['source' => $source->toString(), 'target' => $target->toString()];
        for ($attempt = 1; ; ++$attempt) {
            try {
                $this->connection->transactional(function (Connection $connection) use ($ids): void {
                    $connection->executeStatement(
                        "DELETE FROM {$this->name} moved WHERE moved.{$this->itemColumn} = :source"
                        . " AND EXISTS (SELECT 1 FROM {$this->name} kept WHERE kept.{$this->itemColumn} = :target AND kept.user_id = moved.user_id)",
                        $ids,
                    );
                    $connection->executeStatement("UPDATE {$this->name} SET {$this->itemColumn} = :target WHERE {$this->itemColumn} = :source", $ids);
                });

                return;
            } catch (UniqueConstraintViolationException $violation) {
                if ($attempt === self::MOVE_ATTEMPTS || !self::names($violation, "{$this->name}_pkey")) {
                    throw $violation;
                }
            }
        }
    }

    /**
     * Locks the rows of the items FOR UPDATE inside the caller's transaction, in item and then
     * member order, before a merge moves them: the order in which an account deletion locks one
     * member's rows of a kind (ActivityAccountDeletionLock).
     *
     * @param list<Uuid> $items
     */
    public function lock(array $items): void
    {
        $this->connection->executeQuery(
            "SELECT mark.{$this->itemColumn} FROM {$this->name} mark WHERE mark.{$this->itemColumn} IN (:items) ORDER BY mark.{$this->itemColumn}, mark.user_id FOR UPDATE",
            ['items' => array_map(static fn (Uuid $item): string => $item->toString(), $items)],
            ['items' => ArrayParameterType::STRING],
        )->free();
    }

    /** pdo_pgsql names the constraint only on the message's first line; the DETAIL line after it holds the row's values. */
    private static function names(DriverException $violation, string $constraint): bool
    {
        preg_match_all('/\w+/', explode("\n", $violation->getMessage(), 2)[0], $words);

        return in_array($constraint, $words[0], true);
    }
}
