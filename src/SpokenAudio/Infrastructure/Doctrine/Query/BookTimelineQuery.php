<?php

declare(strict_types=1);

namespace App\SpokenAudio\Infrastructure\Doctrine\Query;

use App\SpokenAudio\Application\Port\BookTimelinesInterface;
use App\SpokenAudio\Domain\Repository\AudiobookRepositoryInterface;
use App\SpokenAudio\Domain\Service\BookChapters;
use App\SpokenAudio\Domain\ValueObject\BookTimeline;
use App\SpokenAudio\Domain\ValueObject\Chapter;
use App\SpokenAudio\Domain\ValueObject\PlayedFile;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/** SQL because the file index belongs to another context and has no association to follow. */
#[AsAlias(BookTimelinesInterface::class)]
final readonly class BookTimelineQuery implements BookTimelinesInterface
{
    public function __construct(
        private Connection $connection,
        private AudiobookRepositoryInterface $books,
        private BookChapters $chapters,
    ) {}

    #[\Override]
    public function of(array $books): array
    {
        $lengths = [];
        foreach ($this->files($books) as $file) {
            $lengths[$file['book_id']][$file['public_id']] = $file['length_ms'];
        }

        return array_map(static fn (array $files): BookTimeline => new BookTimeline($files), $lengths);
    }

    /**
     * The files that play and are there, in playing order.
     *
     * @param list<string> $books IDs
     *
     * @return list<array{id: string, book_id: string, public_id: string, relative_path: string, length_ms: int, title: ?string}>
     */
    public function files(array $books): array
    {
        /** @var list<array{id: string, book_id: string, public_id: string, relative_path: string, length_ms: int, title: ?string}> $files */
        $files = $books === [] ? [] : $this->connection->fetchAllAssociative(
            <<<'SQL'
                SELECT file.id, file.book_id, file.public_id, file.relative_path, file.length_ms, file.tags ->> 'title' AS title
                FROM audiobook_files file
                JOIN library_file_index known ON known.library_id = file.library_id AND known.path = file.path AND known.available
                WHERE file.book_id IN (:books) AND file.position IS NOT NULL
                ORDER BY file.book_id, file.position
                SQL,
            ['books' => $books],
            ['books' => ArrayParameterType::STRING],
        );

        return $files;
    }

    /**
     * @param list<array{id: string, relative_path: string, length_ms: int, title: ?string, ...}> $files in playing order
     *
     * @return list<Chapter> with times from the beginning of the first file
     */
    public function chapters(array $files): array
    {
        $lists = $this->books->findChapters(array_column($files, 'id'));

        return array_map(static fn (array $file): PlayedFile => new PlayedFile(
            $file['length_ms'],
            $file['title'],
            pathinfo($file['relative_path'], PATHINFO_FILENAME),
            $lists[$file['id']] ?? [],
        ), $files) |> $this->chapters->of(...);
    }
}
