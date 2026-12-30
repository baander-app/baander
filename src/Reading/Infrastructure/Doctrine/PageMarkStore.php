<?php

declare(strict_types=1);

namespace App\Reading\Infrastructure\Doctrine;

use App\Reading\Application\Port\PageMarkStoreInterface;
use App\Reading\Domain\Model\PageMark;
use App\Reading\Infrastructure\Doctrine\Entity\PageMarkEntity;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/** SQL where DQL has no form: for the order of row locks, the upsert and UPDATE … FROM. */
#[AsAlias(PageMarkStoreInterface::class)]
final readonly class PageMarkStore implements PageMarkStoreInterface
{
    private const string BOOKMARK = ' FROM ' . PageMarkEntity::class . ' m WHERE m.userId = :member AND m.issueId = :issue AND m.page = :page';

    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    #[\Override]
    public function hasBookmark(Uuid $member, Uuid $issue, int $page): bool
    {
        return $this->entityManager
            ->createQuery('SELECT COUNT(m.id)' . self::BOOKMARK)
            ->setParameters(self::bookmark($member, $issue, $page))
            ->getSingleScalarResult() > 0;
    }

    #[\Override]
    public function count(Uuid $member, Uuid $issue): int
    {
        return (int) $this->entityManager
            ->createQuery('SELECT COUNT(m.id) FROM ' . PageMarkEntity::class . ' m WHERE m.userId = :member AND m.issueId = :issue')
            ->setParameters(['member' => $member->toString(), 'issue' => $issue->toString()])
            ->getSingleScalarResult();
    }

    /** The unique key makes two devices that set one bookmark wait for each other instead of adding two. */
    #[\Override]
    public function setBookmark(Uuid $member, Uuid $issue, int $page, ?string $note, DateTimeImmutable $at): PageMark
    {
        $onStored = $note === null ? 'DO NOTHING' : <<<'SQL'
            DO UPDATE SET note = EXCLUDED.note, updated_at = EXCLUDED.updated_at
            WHERE EXCLUDED.note IS DISTINCT FROM stored.note
            SQL;
        $this->transaction()->executeStatement(
            <<<SQL
                INSERT INTO page_marks AS stored (id, public_id, user_id, issue_id, page, note, created_at, updated_at)
                VALUES (:id, :public_id, :member, :issue, :page, :note, :at, :at)
                ON CONFLICT (user_id, issue_id, page) {$onStored}
                SQL,
            [
                'id' => Uuid::v7()->toString(),
                'public_id' => new PublicId()->toString(),
                ...self::bookmark($member, $issue, $page),
                'note' => $note === null ? null : PageMark::noteOf($note),
                'at' => $at,
            ],
            ['page' => Types::INTEGER, 'at' => Types::DATETIME_IMMUTABLE],
        );
        $row = $this->entityManager
            ->createQuery('SELECT m.publicId, m.page, m.note, m.createdAt, m.updatedAt' . self::BOOKMARK)
            ->execute(self::bookmark($member, $issue, $page))[0];

        return new PageMark(PublicId::fromString($row['publicId']), $row['page'], $row['note'], $row['createdAt'], $row['updatedAt']);
    }

    #[\Override]
    public function removeBookmark(Uuid $member, Uuid $issue, int $page): void
    {
        $this->transaction();
        $this->entityManager->createQuery('DELETE' . self::BOOKMARK)->execute(self::bookmark($member, $issue, $page));
    }

    /** By member, issue and mark: an account deletion locks those of its member in the order of issues and marks. */
    #[\Override]
    public function holdAll(Uuid ...$issues): void
    {
        $this->transaction()->executeQuery(
            'SELECT 1 FROM page_marks WHERE issue_id IN (:issues) ORDER BY user_id, issue_id, id FOR UPDATE',
            ['issues' => array_map(static fn (Uuid $issue): string => $issue->toString(), $issues)],
            ['issues' => ArrayParameterType::STRING],
        )->free();
    }

    #[\Override]
    public function join(Uuid $from, Uuid $into): void
    {
        $issues = ['from' => $from->toString(), 'into' => $into->toString()];
        // The time of the change is that of the note, since nothing else about a bookmark changes.
        $this->transaction()->executeStatement(
            <<<'SQL'
                UPDATE page_marks stored
                SET note = CASE
                        WHEN joined.note IS NULL OR joined.note = stored.note THEN stored.note
                        WHEN joined.updated_at < stored.updated_at THEN concat_ws(E'\n\n', joined.note, stored.note)
                        ELSE concat_ws(E'\n\n', stored.note, joined.note)
                    END,
                    created_at = LEAST(stored.created_at, joined.created_at),
                    updated_at = GREATEST(stored.updated_at, joined.updated_at)
                FROM page_marks joined
                WHERE stored.issue_id = :into AND joined.issue_id = :from
                    AND joined.user_id = stored.user_id AND joined.page = stored.page
                SQL,
            $issues,
        );
        $marks = PageMarkEntity::class;
        $this->entityManager
            ->createQuery("DELETE FROM {$marks} m WHERE m.issueId = :from AND EXISTS (SELECT 1 FROM {$marks} kept WHERE kept.issueId = :into AND kept.userId = m.userId AND kept.page = m.page)")
            ->execute($issues);
        $this->entityManager
            ->createQuery("UPDATE {$marks} m SET m.issueId = :into WHERE m.issueId = :from")
            ->execute($issues);
    }

    /** @return array{member: string, issue: string, page: int} */
    private static function bookmark(Uuid $member, Uuid $issue, int $page): array
    {
        return ['member' => $member->toString(), 'issue' => $issue->toString(), 'page' => $page];
    }

    private function transaction(): Connection
    {
        $connection = $this->entityManager->getConnection();

        return $connection->isTransactionActive()
            ? $connection
            : throw new LogicException('Marks are written inside the transaction that holds their member and issue.');
    }
}
