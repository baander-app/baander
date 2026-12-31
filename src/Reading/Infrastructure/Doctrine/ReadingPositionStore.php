<?php

declare(strict_types=1);

namespace App\Reading\Infrastructure\Doctrine;

use App\Reading\Application\Port\ReadingPositionStoreInterface;
use App\Reading\Application\Query\PublicationRead;
use App\Reading\Application\Query\ReadingState;
use App\Reading\Infrastructure\Doctrine\Entity\ReadingPositionEntity;
use App\Reading\Infrastructure\Doctrine\Query\ReadingCatalogQuery;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/** SQL where DQL has no form: for lock modes other than FOR UPDATE, the upserts and UPDATE … FROM. */
#[AsAlias(ReadingPositionStoreInterface::class)]
final readonly class ReadingPositionStore implements ReadingPositionStoreInterface
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    /**
     * FOR SHARE, because an account deletion holds the account FOR NO KEY UPDATE while it collects
     * the member's positions. FOR KEY SHARE passes that lock: the deletion would hold a position
     * that this transaction waits for, and then wait for the account.
     */
    #[\Override]
    public function holdMember(Uuid $member): bool
    {
        return $this->transaction()->fetchOne('SELECT 1 FROM users WHERE id = :id FOR SHARE', ['id' => $member->toString()]) !== false;
    }

    /** FOR KEY SHARE, the mode of the foreign-key check: it lets imports and corrections change the issue. */
    #[\Override]
    public function holdIssue(PublicId $issue, LibraryReadScope $scope): ?Uuid
    {
        $row = $this->transaction()->fetchAssociative(
            'SELECT id, library_id FROM publication_issues WHERE public_id = :issue FOR KEY SHARE',
            ['issue' => $issue->toString()],
        );

        return $row === false || !$scope->allows(Uuid::fromString($row['library_id'])) ? null : Uuid::fromString($row['id']);
    }

    /** FOR KEY SHARE, as for an issue: a title can be renamed meanwhile. */
    #[\Override]
    public function holdPublication(PublicId $publication): ?Uuid
    {
        $id = $this->transaction()->fetchOne('SELECT id FROM publications WHERE public_id = :publication FOR KEY SHARE', ['publication' => $publication->toString()]);

        return $id === false ? null : Uuid::fromString($id);
    }

    #[\Override]
    public function record(Uuid $member, Uuid $issue, ReadingState $state, DateTimeImmutable $observedAt): void
    {
        $this->transaction()->executeStatement(
            <<<'SQL'
                INSERT INTO reading_positions AS stored (user_id, issue_id, page, observed_at, read_at)
                VALUES (:member, :issue, :page, :observed, :read)
                ON CONFLICT (user_id, issue_id) DO UPDATE
                SET page = EXCLUDED.page,
                    observed_at = EXCLUDED.observed_at,
                    read_at = COALESCE(EXCLUDED.read_at, stored.read_at)
                WHERE EXCLUDED.observed_at > stored.observed_at
                SQL,
            [
                'member' => $member->toString(),
                'issue' => $issue->toString(),
                'page' => $state->page,
                'observed' => $observedAt,
                'read' => $state->readAt,
            ],
            ['page' => Types::INTEGER, 'observed' => Types::DATETIME_IMMUTABLE, 'read' => Types::DATETIME_IMMUTABLE],
        );
    }

    #[\Override]
    public function markUnread(Uuid $member, Uuid $issue, DateTimeImmutable $at): void
    {
        $this->transaction()->executeStatement(
            <<<'SQL'
                INSERT INTO reading_positions AS stored (user_id, issue_id, observed_at)
                VALUES (:member, :issue, :at)
                ON CONFLICT (user_id, issue_id) DO UPDATE
                SET page = NULL, read_at = NULL, observed_at = EXCLUDED.observed_at
                WHERE EXCLUDED.observed_at > stored.observed_at
                SQL,
            ['member' => $member->toString(), 'issue' => $issue->toString(), 'at' => $at],
            ['at' => Types::DATETIME_IMMUTABLE],
        );
    }

    #[\Override]
    public function find(Uuid $member, Uuid $issue): ReadingState
    {
        $row = $this->entityManager
            ->createQuery('SELECT p.page, p.readAt, p.observedAt FROM ' . ReadingPositionEntity::class . ' p WHERE p.userId = :member AND p.issueId = :issue')
            ->execute(['member' => $member->toString(), 'issue' => $issue->toString()])[0] ?? null;

        return $row === null ? new ReadingState() : new ReadingState($row['page'], $row['readAt'], $row['observedAt']);
    }

    /**
     * Takes the issues and then the positions in the order of the issues, as a join of issues does.
     * RETURNING old (PostgreSQL 18) answers the page that a report stored up to this very write.
     */
    #[\Override]
    public function markAllRead(Uuid $member, Uuid $publication, DateTimeImmutable $at): PublicationRead
    {
        $publicIds = $this->holdIssuesOf($member, $publication, 'reading.read_at IS NULL AND ' . ReadingCatalogQuery::PRESENT);
        $marked = $this->transaction()->fetchAllAssociative(
            <<<'SQL'
                INSERT INTO reading_positions AS stored (user_id, issue_id, observed_at, read_at)
                SELECT CAST(:member AS uuid), held.id, CAST(:at AS timestamptz), CAST(:at AS timestamptz)
                FROM unnest(CAST(:issues AS uuid[])) AS held (id)
                ON CONFLICT (user_id, issue_id) DO UPDATE
                SET page = NULL, observed_at = EXCLUDED.observed_at, read_at = EXCLUDED.read_at
                WHERE EXCLUDED.observed_at > stored.observed_at AND stored.read_at IS NULL
                RETURNING new.issue_id, old.page
                SQL,
            ['member' => $member->toString(), 'at' => $at, 'issues' => self::literal(array_keys($publicIds))],
            ['at' => Types::DATETIME_IMMUTABLE],
        );
        $places = [];
        foreach ($marked as ['issue_id' => $issue, 'page' => $page]) {
            if ($page !== null) {
                $places[$publicIds[$issue]] = $page;
            }
        }

        return new PublicationRead($at, count($marked), $places);
    }

    /** The time of the undoing is stored, so that a report from before the mark, which arrives late, changes nothing. */
    #[\Override]
    public function undoAllRead(Uuid $member, Uuid $publication, DateTimeImmutable $readAt, array $places, DateTimeImmutable $at): int
    {
        $publicIds = $this->holdIssuesOf($member, $publication, 'reading.read_at = :read AND reading.observed_at = :read', $readAt);
        $pages = array_map(static fn (string $issue): int|string => $places[$issue] ?? 'NULL', $publicIds);

        return (int) $this->transaction()->executeStatement(
            <<<'SQL'
                UPDATE reading_positions stored
                SET page = held.page, read_at = NULL, observed_at = :at
                FROM unnest(CAST(:issues AS uuid[]), CAST(:pages AS integer[])) AS held (id, page)
                WHERE stored.user_id = :member AND stored.issue_id = held.id AND stored.read_at = :read AND stored.observed_at = :read
                SQL,
            [
                'at' => $at,
                'issues' => self::literal(array_keys($publicIds)),
                'pages' => self::literal($pages),
                'member' => $member->toString(),
                'read' => $readAt,
            ],
            ['at' => Types::DATETIME_IMMUTABLE, 'read' => Types::DATETIME_IMMUTABLE],
        );
    }

    /**
     * @param string $condition on the row `issue` and the member's row `reading`
     *
     * @return array<string, string> the public IDs of the issues by their IDs, in the order of these
     */
    private function holdIssuesOf(Uuid $member, Uuid $publication, string $condition, ?DateTimeImmutable $readAt = null): array
    {
        return $this->transaction()->fetchAllKeyValue(
            <<<SQL
                SELECT issue.id, issue.public_id
                FROM publication_issues issue
                LEFT JOIN reading_positions reading ON reading.issue_id = issue.id AND reading.user_id = :member
                WHERE issue.publication_id = :publication AND {$condition}
                ORDER BY issue.id
                FOR KEY SHARE OF issue
                SQL,
            ['member' => $member->toString(), 'publication' => $publication->toString()] + ($readAt === null ? [] : ['read' => $readAt]),
            ['read' => Types::DATETIME_IMMUTABLE],
        );
    }

    /** @param array<int|string> $values UUIDs, or numbers and NULL, as one array parameter: a statement takes 65,535 at most */
    private static function literal(array $values): string
    {
        return '{' . implode(',', $values) . '}';
    }

    /**
     * The issues come first, as in a report: while they are held FOR UPDATE no position and no mark is
     * added to them. The positions follow in the order of members and issues, and an account deletion locks
     * those of its member in the order of issues.
     */
    #[\Override]
    public function holdAll(Uuid ...$issues): void
    {
        foreach ([
            'SELECT 1 FROM publication_issues WHERE id IN (:issues) ORDER BY id FOR UPDATE',
            'SELECT 1 FROM reading_positions WHERE issue_id IN (:issues) ORDER BY user_id, issue_id FOR UPDATE',
        ] as $locking) {
            $this->transaction()->executeQuery(
                $locking,
                ['issues' => array_map(static fn (Uuid $issue): string => $issue->toString(), $issues)],
                ['issues' => ArrayParameterType::STRING],
            )->free();
        }
    }

    #[\Override]
    public function join(Uuid $from, Uuid $into): void
    {
        $issues = ['from' => $from->toString(), 'into' => $into->toString()];
        $this->transaction()->executeStatement(
            <<<'SQL'
                UPDATE reading_positions stored
                SET page = CASE WHEN joined.observed_at > stored.observed_at THEN joined.page ELSE stored.page END,
                    observed_at = GREATEST(stored.observed_at, joined.observed_at),
                    read_at = GREATEST(stored.read_at, joined.read_at)
                FROM reading_positions joined
                WHERE stored.issue_id = :into AND joined.issue_id = :from AND joined.user_id = stored.user_id
                SQL,
            $issues,
        );
        $positions = ReadingPositionEntity::class;
        $this->entityManager
            ->createQuery("DELETE FROM {$positions} p WHERE p.issueId = :from AND p.userId IN (SELECT kept.userId FROM {$positions} kept WHERE kept.issueId = :into)")
            ->execute($issues);
        $this->entityManager
            ->createQuery("UPDATE {$positions} p SET p.issueId = :into WHERE p.issueId = :from")
            ->execute($issues);
    }

    private function transaction(): Connection
    {
        $connection = $this->entityManager->getConnection();

        return $connection->isTransactionActive()
            ? $connection
            : throw new LogicException('Reading positions are written inside the transaction that holds their member and issue.');
    }
}
