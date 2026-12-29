<?php

declare(strict_types=1);

namespace App\Reading\Infrastructure\Doctrine\Query;

use App\Reading\Application\Port\IssueCopyResolverInterface;
use App\Reading\Application\Port\ResolvedIssueCopy;
use App\Reading\Domain\ValueObject\CopyCondition;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/** SQL because DQL has no lateral join, which the catalog's lists need to choose a copy per issue. */
#[AsAlias(IssueCopyResolverInterface::class)]
final readonly class IssueCopyResolver implements IssueCopyResolverInterface
{
    /** The copies of the row `issue`, the best one first; `file` is null for a copy whose file is gone. */
    public const string COPIES_BEST_FIRST = <<<'SQL'
        FROM issue_copies copy
        LEFT JOIN library_file_index file ON file.library_id = copy.library_id AND file.path = copy.path AND file.available
        WHERE copy.issue_id = issue.id
        ORDER BY file.id IS NULL, copy.condition <> 'readable', copy.has_text DESC, copy.size DESC, copy.created_at, copy.id
        SQL;

    public function __construct(private Connection $connection)
    {
    }

    #[\Override]
    public function best(PublicId $issue, LibraryReadScope $scope): ?ResolvedIssueCopy
    {
        $copies = self::COPIES_BEST_FIRST;
        $row = $this->connection->fetchAssociative(
            <<<SQL
                SELECT best.*
                FROM publication_issues issue
                CROSS JOIN LATERAL (
                    SELECT copy.id, copy.library_id, copy.path, copy.page_count, copy.condition, copy.has_text,
                        file.id IS NOT NULL AS available, file.hash, file.size, file.modified_at
                    {$copies}
                    LIMIT 1
                ) best
                WHERE issue.public_id = :issue AND best.available
                SQL,
            ['issue' => $issue->toString()],
        );
        if ($row === false || !$scope->allows(Uuid::fromString($row['library_id']))) {
            return null;
        }

        return new ResolvedIssueCopy(
            id: Uuid::fromString($row['id']),
            libraryId: Uuid::fromString($row['library_id']),
            path: $row['path'],
            hash: $row['hash'],
            pageCount: $row['page_count'],
            condition: CopyCondition::from($row['condition']),
            hasText: $row['has_text'],
            size: $row['size'],
            modifiedAt: $row['modified_at'],
        );
    }
}
