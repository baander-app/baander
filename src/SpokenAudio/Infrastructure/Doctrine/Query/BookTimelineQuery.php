<?php

declare(strict_types=1);

namespace App\SpokenAudio\Infrastructure\Doctrine\Query;

use App\Shared\Domain\Model\PublicId;
use App\SpokenAudio\Application\Port\BookTimelinesInterface;
use App\SpokenAudio\Domain\Repository\AudiobookRepositoryInterface;
use App\SpokenAudio\Domain\Service\BookChapters;
use App\SpokenAudio\Domain\ValueObject\BookTimeline;
use App\SpokenAudio\Domain\ValueObject\Chapter;
use App\SpokenAudio\Domain\ValueObject\PlayedFile;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * SQL because the file index belongs to another context and has no association to follow.
 *
 * @phpstan-type FileRow array{
 *     id: string, book_id: string, public_id: string, library_id: string, path: string, relative_path: string, hash: string,
 *     length_ms: int, codec: ?string, stream_index: ?int, channels: ?int, title: ?string, book_public_id: string,
 * }
 */
#[AsAlias(BookTimelinesInterface::class)]
final readonly class BookTimelineQuery implements BookTimelinesInterface
{
    /** The most chapters that are loaded for a book. A crafted file can have as many alone, and a request loads those of all files. */
    public const int MOST_CHAPTERS = 10_000;

    private const string COLUMNS = <<<'SQL'
        file.id, file.book_id, file.public_id, file.library_id, file.path, file.relative_path, file.hash, file.length_ms,
        file.codec, file.stream_index, file.channels, file.tags ->> 'title' AS title, book.public_id AS book_public_id
        SQL;

    /** The files that have a place in their book and are there. */
    private const string PLAYING = <<<'SQL'
        FROM audiobook_files file
        JOIN audiobooks book ON book.id = file.book_id
        JOIN library_file_index known ON known.library_id = file.library_id AND known.path = file.path AND known.available
        WHERE file.position IS NOT NULL
        SQL;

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
     * @return list<FileRow>
     */
    public function files(array $books): array
    {
        /** @var list<FileRow> $files */
        $files = $books === [] ? [] : $this->connection->fetchAllAssociative(
            'SELECT ' . self::COLUMNS . ' ' . self::PLAYING . ' AND file.book_id IN (:books) ORDER BY file.book_id, file.position',
            ['books' => $books],
            ['books' => ArrayParameterType::STRING],
        );

        return $files;
    }

    /** @return FileRow|null */
    public function file(PublicId $file): ?array
    {
        /** @var FileRow|false $row */
        $row = $this->connection->fetchAssociative(
            'SELECT ' . self::COLUMNS . ' ' . self::PLAYING . ' AND file.public_id = :file',
            ['file' => $file->toString()],
        );

        return $row === false ? null : $row;
    }

    /**
     * The files whose lists would exceed {@see self::MOST_CHAPTERS} count as files without one, so each of
     * them is a chapter.
     *
     * @param list<array{id: string, relative_path: string, length_ms: int, title: ?string, ...}> $files in playing order
     *
     * @return list<Chapter> with times from the beginning of the first file
     */
    public function chapters(array $files): array
    {
        $ids = array_column($files, 'id');
        $counts = $this->chapterCounts($ids);
        if (array_sum($counts) > self::MOST_CHAPTERS && $this->repeatOneList($ids, $counts)) {
            $lists = array_fill_keys($ids, $this->books->findChapters([$ids[0]])[$ids[0]]);
        } else {
            $sum = 0;
            $within = array_filter($ids, static function (string $id) use ($counts, &$sum): bool {
                $sum += $counts[$id] ?? 0;

                return $sum <= self::MOST_CHAPTERS;
            });
            $lists = $this->books->findChapters(array_values($within));
        }

        return array_map(static fn (array $file): PlayedFile => new PlayedFile(
            $file['length_ms'],
            $file['title'],
            pathinfo($file['relative_path'], PATHINFO_FILENAME),
            $lists[$file['id']] ?? [],
        ), $files) |> $this->chapters->of(...);
    }

    /**
     * @param list<string> $files IDs
     *
     * @return array<string, int> without files that have none
     */
    private function chapterCounts(array $files): array
    {
        // The chapters of a file are numbered from 1, so its last one is their number; the primary key finds it at once.
        return $files === [] ? [] : $this->connection->fetchAllKeyValue(
            <<<'SQL'
                SELECT file.id, last.position
                FROM audiobook_files file
                CROSS JOIN LATERAL (
                    SELECT chapter.position FROM audiobook_chapters chapter
                    WHERE chapter.file_id = file.id
                    ORDER BY chapter.position DESC
                    LIMIT 1
                ) last
                WHERE file.id IN (:files)
                SQL,
            ['files' => $files],
            ['files' => ArrayParameterType::STRING],
        );
    }

    /**
     * Whether each file holds the list of the whole book, as some programs write it.
     *
     * @param list<string>       $files  IDs
     * @param array<string, int> $counts
     */
    private function repeatOneList(array $files, array $counts): bool
    {
        return count($counts) === count($files) && count(array_unique($counts)) === 1 && $this->connection->fetchOne(
            <<<'SQL'
                SELECT NOT EXISTS (
                    SELECT 1
                    FROM audiobook_chapters one
                    JOIN audiobook_chapters first ON first.file_id = :first AND first.position = one.position
                    WHERE one.file_id IN (:files) AND (one.title, one.start_ms, one.end_ms) IS DISTINCT FROM (first.title, first.start_ms, first.end_ms)
                )
                SQL,
            ['first' => $files[0], 'files' => $files],
            ['files' => ArrayParameterType::STRING],
        );
    }
}
