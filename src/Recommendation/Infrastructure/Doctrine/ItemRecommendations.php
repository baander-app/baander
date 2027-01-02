<?php

declare(strict_types=1);

namespace App\Recommendation\Infrastructure\Doctrine;

use App\Recommendation\Domain\ValueObject\RecommendationType;
use App\Recommendation\Infrastructure\Doctrine\Entity\RecommendationEntity;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Infrastructure\Doctrine\UniqueConflictRetry;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The recommendations from or to items that are merged or removed. They name their source and target by
 * type and internal ID, so an item's are the rows with its type and ID on either side. Every method runs
 * as a statement inside the caller's transaction, and the recommendations that the unit of work holds of
 * a merged or removed item leave it.
 *
 * SQL because DQL joins no list of values. The items of a call are three arrays of one length: the type,
 * the ID, and the ID of the item that takes its place.
 */
final readonly class ItemRecommendations
{
    private const string SAME_RECOMMENDATION_KEY = 'uniq_recommendations_source_target_name_user_id';

    /** The items, and the IDs of the rows that name one, each end through its index. */
    private const string AFFECTED = <<<'SQL'
        moved AS (
            SELECT * FROM unnest(CAST(:types AS text[]), CAST(:items AS text[]), CAST(:successors AS text[])) item (type, id, successor)
        ), affected AS MATERIALIZED (
            SELECT rec.id FROM moved JOIN recommendations rec ON rec.source_type = moved.type AND rec.source_id = moved.id
            UNION
            SELECT rec.id FROM moved JOIN recommendations rec ON rec.target_type = moved.type AND rec.target_id = moved.id
        )
        SQL;

    /** The affected rows with the items that take the place of theirs. */
    private const string RENAMED = self::AFFECTED . <<<'SQL'
        , renamed AS (
            SELECT rec.id, rec.name, rec.user_id, rec.origin, rec.source_type, rec.target_type,
                   COALESCE(source.successor, rec.source_id) AS source_id, COALESCE(target.successor, rec.target_id) AS target_id
            FROM recommendations rec
            LEFT JOIN moved source ON source.type = rec.source_type AND source.id = rec.source_id
            LEFT JOIN moved target ON target.type = rec.target_type AND target.id = rec.target_id
            WHERE rec.id IN (SELECT id FROM affected)
        )
        SQL;

    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Locks, FOR UPDATE and in ID order, every recommendation that names one of the items. An account
     * deletion locks a member's in that order too, so neither holds one that the other waits for.
     *
     * @param list<array{RecommendationType, Uuid}> $items
     *
     * @return bool whether there are any
     */
    public function lock(array $items): bool
    {
        return $items !== [] && $this->connection()->fetchFirstColumn(
            'WITH ' . self::AFFECTED . ' SELECT rec.id FROM recommendations rec WHERE rec.id IN (SELECT id FROM affected) ORDER BY rec.id FOR UPDATE',
            self::parameters($items),
        ) !== [];
    }

    /**
     * Points every recommendation from or to one of the items at the item of the same type that takes
     * its place. One that would then recommend an item to itself, or that duplicates one the other item
     * already has, is deleted; of several that become the same, a member's stays before the generator's,
     * and then the oldest. Each row changes in one update: a second one would check its foreign key to
     * the member, whom an account deletion may hold.
     *
     * @param list<array{RecommendationType, Uuid, Uuid}> $items each item and the one that takes its place, which is none of the items
     */
    public function move(array $items): void
    {
        if ($items === []) {
            return;
        }
        $parameters = self::parameters($items);
        UniqueConflictRetry::run($this->connection(), self::SAME_RECOMMENDATION_KEY, static function (Connection $connection) use ($parameters): void {
            $connection->executeStatement(
                'WITH ' . self::RENAMED . <<<'SQL'
                    , ranked AS (
                        SELECT *, ROW_NUMBER() OVER (
                            PARTITION BY source_type, source_id, target_type, target_id, name, user_id ORDER BY (origin = 'member') DESC, id
                        ) AS place
                        FROM renamed
                    )
                    DELETE FROM recommendations rec USING ranked
                    WHERE rec.id = ranked.id AND (
                        ranked.place > 1
                        OR (ranked.source_type = ranked.target_type AND ranked.source_id = ranked.target_id)
                        OR EXISTS (
                            SELECT 1 FROM recommendations kept
                            WHERE kept.source_type = ranked.source_type AND kept.source_id = ranked.source_id
                              AND kept.target_type = ranked.target_type AND kept.target_id = ranked.target_id
                              AND kept.name = ranked.name AND kept.user_id IS NOT DISTINCT FROM ranked.user_id
                        )
                    )
                    SQL,
                $parameters,
            );
            $connection->executeStatement(
                'WITH ' . self::RENAMED . ' UPDATE recommendations rec SET source_id = renamed.source_id, target_id = renamed.target_id FROM renamed WHERE rec.id = renamed.id',
                $parameters,
            );
        });
        $this->release($items);
    }

    public function delete(RecommendationType $type, Uuid $item): void
    {
        $this->connection()->executeStatement(
            'WITH ' . self::AFFECTED . ' DELETE FROM recommendations rec WHERE rec.id IN (SELECT id FROM affected)',
            self::parameters([[$type, $item]]),
        );
        $this->release([[$type, $item]]);
    }

    private function connection(): Connection
    {
        return $this->entityManager->getConnection();
    }

    /**
     * Types and IDs have no character that an array literal would quote.
     *
     * @param list<array{0: RecommendationType, 1: Uuid, 2?: Uuid}> $items
     *
     * @return array{types: string, items: string, successors: string}
     */
    private static function parameters(array $items): array
    {
        $literal = static fn (array $values): string => '{' . implode(',', $values) . '}';

        return [
            'types' => $items |> (static fn (array $items): array => array_map(static fn (array $item): string => (string) $item[0], $items)) |> $literal(...),
            'items' => $items |> (static fn (array $items): array => array_map(static fn (array $item): string => $item[1]->toString(), $items)) |> $literal(...),
            'successors' => $items |> (static fn (array $items): array => array_map(static fn (array $item): string => ($item[2] ?? $item[1])->toString(), $items)) |> $literal(...),
        ];
    }

    /**
     * The recommendations this manager holds of the items no longer match their rows; nothing refers to them.
     *
     * @param list<array{0: RecommendationType, 1: Uuid, 2?: Uuid}> $items
     */
    private function release(array $items): void
    {
        $named = [];
        foreach ($items as [$type, $item]) {
            $named[$type . ' ' . $item->toString()] = true;
        }
        foreach ($this->entityManager->getUnitOfWork()->getIdentityMap()[RecommendationEntity::class] ?? [] as $recommendation) {
            if ($recommendation instanceof RecommendationEntity && (
                isset($named[$recommendation->getSourceType() . ' ' . $recommendation->getSourceId()])
                || isset($named[$recommendation->getTargetType() . ' ' . $recommendation->getTargetId()])
            )) {
                $this->entityManager->detach($recommendation);
            }
        }
    }
}
