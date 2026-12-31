<?php

declare(strict_types=1);

namespace App\Reading\Infrastructure\Doctrine;

use App\Reading\Application\Port\PageMarkStoreInterface;
use App\Reading\Domain\Model\PageMark;
use App\Reading\Domain\ValueObject\Passage;
use App\Reading\Infrastructure\Doctrine\Entity\PageMarkEntity;
use App\Reading\Infrastructure\Doctrine\Entity\PublicationIssueEntity;
use App\Reading\Infrastructure\Doctrine\Query\PageMarkQuery;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\Service\MarkText;
use App\Shared\Domain\ValueObject\MarkColor;
use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/** SQL where DQL has no form: for the order of row locks, the upsert, IS DISTINCT FROM and UPDATE … FROM. */
#[AsAlias(PageMarkStoreInterface::class)]
final readonly class PageMarkStore implements PageMarkStoreInterface
{
    private const string BOOKMARK = ' FROM ' . PageMarkEntity::class . ' m WHERE m.userId = :member AND m.issueId = :issue AND m.page = :page AND m.color IS NULL';

    private const string MARK = ' FROM ' . PageMarkEntity::class . ' m WHERE m.userId = :member AND m.publicId = :mark';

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
                ON CONFLICT (user_id, issue_id, page) WHERE color IS NULL {$onStored}
                SQL,
            [
                'id' => Uuid::v7()->toString(),
                'public_id' => new PublicId()->toString(),
                ...self::bookmark($member, $issue, $page),
                'note' => $note === null ? null : MarkText::plain($note),
                'at' => $at,
            ],
            ['page' => Types::INTEGER, 'at' => Types::DATETIME_IMMUTABLE],
        );

        return $this->entityManager
            ->createQuery('SELECT ' . PageMarkQuery::COLUMNS . self::BOOKMARK)
            ->execute(self::bookmark($member, $issue, $page))[0]
            |> PageMarkQuery::mark(...);
    }

    #[\Override]
    public function addHighlight(Uuid $member, Uuid $issue, int $page, Passage $passage, string $note, DateTimeImmutable $at): PageMark
    {
        $mark = new PageMark(new PublicId(), $page, MarkText::plain($note), $passage, $at, $at);
        $this->transaction();
        $this->entityManager->persist(new PageMarkEntity(
            id: Uuid::v7(),
            publicId: $mark->publicId->toString(),
            userId: $member,
            issueId: $issue,
            page: $page,
            note: $mark->note,
            text: $passage->text,
            color: $passage->color->value,
            lines: $passage->lines,
            createdAt: $at,
            updatedAt: $at,
        ));
        $this->entityManager->flush();

        return $mark;
    }

    #[\Override]
    public function issueOf(Uuid $member, PublicId $mark): ?PublicId
    {
        $issue = $this->entityManager
            ->createQuery('SELECT i.publicId FROM ' . PublicationIssueEntity::class . ' i WHERE i.id IN (SELECT m.issueId' . self::MARK . ')')
            ->execute(self::markOf($member, $mark))[0]['publicId'] ?? null;

        return $issue === null ? null : PublicId::fromString($issue);
    }

    #[\Override]
    public function find(Uuid $member, PublicId $mark): ?PageMark
    {
        $row = $this->entityManager
            ->createQuery('SELECT ' . PageMarkQuery::COLUMNS . self::MARK)
            ->execute(self::markOf($member, $mark))[0] ?? null;

        return $row === null ? null : PageMarkQuery::mark($row);
    }

    #[\Override]
    public function change(Uuid $member, PublicId $mark, ?string $note, ?MarkColor $color, DateTimeImmutable $at): ?PageMark
    {
        // Only what is given is set, so that two devices can change the note and the color at once.
        $this->transaction()->executeStatement(
            <<<'SQL'
                UPDATE page_marks
                SET note = CASE WHEN :keeps_note THEN note ELSE :note END, color = COALESCE(:color, color), updated_at = :at
                WHERE user_id = :member AND public_id = :mark
                    AND ((NOT :keeps_note AND note IS DISTINCT FROM :note) OR color <> :color)
                SQL,
            [
                ...self::markOf($member, $mark),
                'keeps_note' => $note === null,
                'note' => MarkText::plain((string) $note),
                'color' => $color?->value,
                'at' => $at,
            ],
            ['keeps_note' => Types::BOOLEAN, 'at' => Types::DATETIME_IMMUTABLE],
        );

        return $this->find($member, $mark);
    }

    #[\Override]
    public function remove(Uuid $member, PublicId $mark): void
    {
        $this->transaction();
        $this->entityManager->createQuery('DELETE' . self::MARK)->execute(self::markOf($member, $mark));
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
                    AND stored.color IS NULL AND joined.color IS NULL
                SQL,
            $issues,
        );
        $marks = PageMarkEntity::class;
        $this->entityManager
            ->createQuery("DELETE FROM {$marks} m WHERE m.issueId = :from AND m.color IS NULL AND EXISTS (SELECT 1 FROM {$marks} kept WHERE kept.issueId = :into AND kept.userId = m.userId AND kept.page = m.page AND kept.color IS NULL)")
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

    /** @return array{member: string, mark: string} */
    private static function markOf(Uuid $member, PublicId $mark): array
    {
        return ['member' => $member->toString(), 'mark' => $mark->toString()];
    }

    private function transaction(): Connection
    {
        $connection = $this->entityManager->getConnection();

        return $connection->isTransactionActive()
            ? $connection
            : throw new LogicException('Marks are written inside the transaction that holds their member and issue.');
    }
}
