<?php

declare(strict_types=1);

namespace App\Reading\Infrastructure\Doctrine\Query;

use App\Reading\Application\Port\PageMarkReadInterface;
use App\Reading\Domain\Model\PageMark;
use App\Reading\Domain\ValueObject\Passage;
use App\Reading\Infrastructure\Doctrine\Entity\PageMarkEntity;
use App\Reading\Infrastructure\Doctrine\Entity\PublicationIssueEntity;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Shared\Domain\ValueObject\MarkColor;
use App\Shared\Infrastructure\Doctrine\MarkWords;
use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(PageMarkReadInterface::class)]
final readonly class PageMarkQuery implements PageMarkReadInterface
{
    /** What mark() reads of the entity `m`. */
    public const string COLUMNS = 'm.publicId, m.page, m.note, m.text, m.color, m.lines, m.createdAt, m.updatedAt';

    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    #[\Override]
    public function inIssue(PublicId $issue, Uuid $member): array
    {
        $rows = $this->entityManager->createQuery(
            'SELECT ' . self::COLUMNS . ' FROM ' . PageMarkEntity::class . ' m'
            . ' JOIN ' . PublicationIssueEntity::class . ' i WITH i.id = m.issueId'
            . ' WHERE i.publicId = :issue AND m.userId = :member ORDER BY m.page, m.createdAt, m.id',
        )->execute(['issue' => $issue->toString(), 'member' => $member->toString()]);

        return array_map(self::mark(...), $rows);
    }

    /** @param array{publicId: string, page: int, note: ?string, text: ?string, color: ?string, lines: ?list<array{int, int, int, int}>, createdAt: DateTimeImmutable, updatedAt: DateTimeImmutable} $row */
    public static function mark(array $row): PageMark
    {
        return new PageMark(
            PublicId::fromString($row['publicId']),
            $row['page'],
            $row['note'],
            $row['color'] === null ? null : new Passage((string) $row['text'], MarkColor::from($row['color']), $row['lines'] ?? []),
            $row['createdAt'],
            $row['updatedAt'],
        );
    }

    /** SQL because DQL has neither ILIKE nor ALL over a list of patterns. */
    #[\Override]
    public function everywhere(Uuid $member, SearchOptions $options, LibraryReadScope $scope): array
    {
        [$noted, $words] = MarkWords::condition($options->getQuery(), 'mark.note', 'mark.text');
        [$allowed, $present] = [ReadingCatalogQuery::inScope($scope, 'issue'), ReadingCatalogQuery::PRESENT];
        $from = <<<SQL
            FROM page_marks mark
            JOIN publication_issues issue ON issue.id = mark.issue_id
            WHERE mark.user_id = :member AND {$noted} AND {$allowed} AND {$present}
            SQL;
        $parameters = [
            'member' => $member->toString(),
            'words' => $words,
            'libraries' => $scope->getLibraryIds(),
        ];
        $types = ['words' => ArrayParameterType::STRING, 'libraries' => ArrayParameterType::STRING];
        $connection = $this->entityManager->getConnection();
        $rows = $connection->fetchAllAssociative(
            "SELECT issue.public_id AS issue, mark.public_id, mark.page, mark.note, mark.text, mark.color, mark.lines, mark.created_at, mark.updated_at {$from}"
            . ' ORDER BY mark.updated_at DESC, mark.id DESC LIMIT :limit OFFSET :offset',
            $parameters + ['limit' => $options->getLimit(), 'offset' => $options->getOffset()],
            $types,
        );

        return [
            'total' => $connection->fetchOne("SELECT count(*) {$from}", $parameters, $types),
            'marks' => array_map(static fn (array $row): array => [
                'issue' => $row['issue'],
                'mark' => self::mark([
                    'publicId' => $row['public_id'],
                    'page' => $row['page'],
                    'note' => $row['note'],
                    'text' => $row['text'],
                    'color' => $row['color'],
                    'lines' => $row['lines'] === null ? null : json_decode($row['lines'], true, flags: JSON_THROW_ON_ERROR),
                    'createdAt' => new DateTimeImmutable($row['created_at']),
                    'updatedAt' => new DateTimeImmutable($row['updated_at']),
                ]),
            ], $rows),
        ];
    }
}
