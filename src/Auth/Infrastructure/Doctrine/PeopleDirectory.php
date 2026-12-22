<?php

declare(strict_types=1);

namespace App\Auth\Infrastructure\Doctrine;

use App\Auth\Application\DTO\DirectoryPerson;
use App\Auth\Application\Port\PeopleDirectoryInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * Matches with strpos() on the lowered name rather than LIKE, so `%` and `_` in the fragment
 * match themselves. The users table of one server is small enough to scan for each search.
 */
#[AsAlias(PeopleDirectoryInterface::class)]
final readonly class PeopleDirectory implements PeopleDirectoryInterface
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    public function findByName(string $fragment, int $limit, array $rankFirst = [], ?Uuid $excluding = null): array
    {
        /** @var list<array{public_id: string, name: string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            <<<'SQL'
                SELECT public_id, name
                FROM users
                WHERE NOT disabled
                  AND (guest_expires_at IS NULL OR guest_expires_at > now())
                  AND strpos(lower(name), lower(:fragment)) > 0
                  AND id IS DISTINCT FROM CAST(:excluding AS uuid)
                ORDER BY array_position(CAST(:rank AS uuid[]), id) NULLS LAST, name, id
                LIMIT :limit
                SQL,
            [
                'fragment' => $fragment,
                'excluding' => $excluding?->toString(),
                'rank' => self::uuidArray($rankFirst),
                'limit' => $limit,
            ],
            ['limit' => ParameterType::INTEGER],
        );

        return array_map(
            static fn (array $row): DirectoryPerson => new DirectoryPerson(PublicId::fromString($row['public_id']), $row['name']),
            $rows,
        );
    }

    public function findByIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        /** @var list<array{id: string, public_id: string, name: string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            'SELECT id, public_id, name FROM users WHERE id = ANY(CAST(:ids AS uuid[]))',
            ['ids' => self::uuidArray($ids)],
        );

        $people = [];
        foreach ($rows as $row) {
            $people[(string) $row['id']] = new DirectoryPerson(PublicId::fromString((string) $row['public_id']), (string) $row['name']);
        }

        return $people;
    }

    /** @param list<Uuid> $ids */
    private static function uuidArray(array $ids): string
    {
        return '{' . implode(',', array_map(static fn (Uuid $id): string => $id->toString(), $ids)) . '}';
    }
}
