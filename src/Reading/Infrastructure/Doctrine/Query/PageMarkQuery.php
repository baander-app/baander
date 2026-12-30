<?php

declare(strict_types=1);

namespace App\Reading\Infrastructure\Doctrine\Query;

use App\Reading\Application\Port\PageMarkReadInterface;
use App\Reading\Domain\Model\PageMark;
use App\Reading\Infrastructure\Doctrine\Entity\PageMarkEntity;
use App\Reading\Infrastructure\Doctrine\Entity\PublicationIssueEntity;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(PageMarkReadInterface::class)]
final readonly class PageMarkQuery implements PageMarkReadInterface
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    #[\Override]
    public function inIssue(PublicId $issue, Uuid $member): array
    {
        $rows = $this->entityManager->createQuery(
            'SELECT m.publicId, m.page, m.note, m.createdAt, m.updatedAt FROM ' . PageMarkEntity::class . ' m'
            . ' JOIN ' . PublicationIssueEntity::class . ' i WITH i.id = m.issueId'
            . ' WHERE i.publicId = :issue AND m.userId = :member ORDER BY m.page, m.createdAt, m.id',
        )->execute(['issue' => $issue->toString(), 'member' => $member->toString()]);

        return array_map(
            static fn (array $row): PageMark => new PageMark(PublicId::fromString($row['publicId']), $row['page'], $row['note'], $row['createdAt'], $row['updatedAt']),
            $rows,
        );
    }

    /** SQL because DQL has neither ILIKE nor ALL over a list of patterns. */
    #[\Override]
    public function everywhere(Uuid $member, SearchOptions $options, LibraryReadScope $scope): array
    {
        $query = mb_scrub($options->getQuery());
        $words = preg_split('/\s+/u', $query, flags: PREG_SPLIT_NO_EMPTY) ?: [];
        $noted = $words === [] ? 'TRUE' : 'mark.note ILIKE ALL (ARRAY[:words])';
        [$allowed, $present] = [ReadingCatalogQuery::inScope($scope, 'issue'), ReadingCatalogQuery::PRESENT];
        $from = <<<SQL
            FROM page_marks mark
            JOIN publication_issues issue ON issue.id = mark.issue_id
            WHERE mark.user_id = :member AND {$noted} AND {$allowed} AND {$present}
            SQL;
        $parameters = [
            'member' => $member->toString(),
            'words' => array_map(static fn (string $word): string => '%' . addcslashes($word, '%_\\') . '%', $words),
            'libraries' => $scope->getLibraryIds(),
        ];
        $types = ['words' => ArrayParameterType::STRING, 'libraries' => ArrayParameterType::STRING];
        $connection = $this->entityManager->getConnection();
        $rows = $connection->fetchAllAssociative(
            "SELECT issue.public_id AS issue, mark.public_id, mark.page, mark.note, mark.created_at, mark.updated_at {$from}"
            . ' ORDER BY mark.updated_at DESC, mark.id DESC LIMIT :limit OFFSET :offset',
            $parameters + ['limit' => $options->getLimit(), 'offset' => $options->getOffset()],
            $types,
        );

        return [
            'total' => $connection->fetchOne("SELECT count(*) {$from}", $parameters, $types),
            'marks' => array_map(static fn (array $row): array => [
                'issue' => $row['issue'],
                'mark' => new PageMark(
                    PublicId::fromString($row['public_id']),
                    $row['page'],
                    $row['note'],
                    new DateTimeImmutable($row['created_at']),
                    new DateTimeImmutable($row['updated_at']),
                ),
            ], $rows),
        ];
    }
}
