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
