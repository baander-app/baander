<?php

declare(strict_types=1);

namespace App\Books\Infrastructure\Doctrine\Query;

use App\Books\Application\Port\BookFileResolverInterface;
use App\Books\Application\Port\ResolvedBookFile;
use App\Books\Domain\ValueObject\BookCondition;
use App\Books\Domain\ValueObject\BookLayout;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/** SQL because DQL has no lateral join, which the lists need to choose a file for each book. */
#[AsAlias(BookFileResolverInterface::class)]
final readonly class BookFileResolver implements BookFileResolverInterface
{
    /**
     * The files of the row `book`, the best one first; `known` is null for a file that is gone. Of two that can be
     * read the older stays the best, because the places of the members count its text.
     */
    public const string FILES_BEST_FIRST = <<<'SQL'
        FROM book_files file
        LEFT JOIN library_file_index known ON known.library_id = file.library_id AND known.path = file.path AND known.available
        WHERE file.book_id = book.id
        ORDER BY known.id IS NULL, file.condition <> 'readable', file.created_at, file.id
        SQL;

    public function __construct(private Connection $connection)
    {
    }

    #[\Override]
    public function best(PublicId $book, LibraryReadScope $scope): ?ResolvedBookFile
    {
        $file = $this->bestOf([$book->toString()])[$book->toString()] ?? null;

        return $file !== null && $scope->allows($file->libraryId) ? $file : null;
    }

    #[\Override]
    public function bestOf(array $books): array
    {
        if ($books === []) {
            return [];
        }
        $files = self::FILES_BEST_FIRST;
        $rows = $this->connection->fetchAllAssociative(
            <<<SQL
                SELECT book.public_id AS book, best.*
                FROM books book
                CROSS JOIN LATERAL (
                    SELECT file.id, file.library_id, file.path, file.relative_path, file.hash AS read_hash, file.condition, file.layout, file.numbering,
                        file.rules_version, known.id IS NOT NULL AS available, known.hash, known.size, known.modified_at
                    {$files}
                    LIMIT 1
                ) best
                WHERE book.public_id IN (:books) AND best.available
                SQL,
            ['books' => $books],
            ['books' => ArrayParameterType::STRING],
        );

        return array_column(array_map(static fn (array $row): array => ['book' => $row['book'], 'file' => new ResolvedBookFile(
            id: Uuid::fromString($row['id']),
            libraryId: Uuid::fromString($row['library_id']),
            path: $row['path'],
            relativePath: $row['relative_path'],
            hash: $row['hash'],
            size: $row['size'],
            modifiedAt: $row['modified_at'],
            readHash: $row['read_hash'],
            condition: BookCondition::from($row['condition']),
            layout: BookLayout::fromArray(json_decode($row['layout'], true, flags: JSON_THROW_ON_ERROR)),
            numbering: $row['numbering'],
            rules: $row['rules_version'],
        )], $rows), 'file', 'book');
    }
}
