<?php

declare(strict_types=1);

namespace App\SpokenAudio\Infrastructure;

use App\Media\Application\DTO\SpokenChapter;
use App\Media\Application\DTO\SpokenFile;
use App\Media\Application\DTO\SpokenItem;
use App\Media\Application\Port\SpokenItemsInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Domain\ValueObject\Chapter;
use App\SpokenAudio\Infrastructure\Doctrine\Query\BookTimelineQuery;
use App\SpokenAudio\Infrastructure\Doctrine\Query\EpisodeTimelineQuery;
use Doctrine\DBAL\Connection;

/** The audiobooks and podcast episodes as a player needs them: the files that are there, in playing order. */
final readonly class PlayableItems implements SpokenItemsInterface
{
    public function __construct(
        private Connection $connection,
        private BookTimelineQuery $timelines,
        private EpisodeTimelineQuery $episodes,
    ) {}

    #[\Override]
    public function libraryOf(PublicId $item): ?Uuid
    {
        $library = $this->connection->fetchOne(
            'SELECT library_id FROM audiobooks WHERE public_id = :item UNION ALL SELECT library_id FROM podcast_episodes WHERE public_id = :item',
            ['item' => $item->toString()],
        );

        return $library === false ? null : Uuid::fromString($library);
    }

    #[\Override]
    public function item(PublicId $item): ?SpokenItem
    {
        return $this->book($item) ?? $this->episode($item);
    }

    #[\Override]
    public function isAwaited(PublicId $item): bool
    {
        $episode = $this->connection->fetchAssociative(
            'SELECT episode.path FROM podcast_episodes episode JOIN podcast_enclosures listed ON listed.episode_id = episode.id WHERE episode.public_id = :item',
            ['item' => $item->toString()],
        );

        return $episode !== false && ($episode['path'] === null || !is_file($episode['path']));
    }

    #[\Override]
    public function file(PublicId $file): ?SpokenFile
    {
        $row = $this->timelines->file($file);
        if ($row !== null) {
            return self::spokenFile($row, PublicId::fromString($row['book_public_id']));
        }
        $episode = $this->episodes->file($file);

        return $episode === null ? null : self::spokenFile($episode, $file);
    }

    private function book(PublicId $item): ?SpokenItem
    {
        /** @var array{id: string, library_id: string, title: string, authors: string, cover: ?string}|false $book */
        $book = $this->connection->fetchAssociative(
            <<<'SQL'
                SELECT book.id, book.library_id, book.title, book.authors, cover.public_id AS cover
                FROM audiobooks book
                LEFT JOIN images cover ON cover.id = book.cover_image_id
                WHERE book.public_id = :item
                SQL,
            ['item' => $item->toString()],
        );
        $files = $book === false ? [] : $this->timelines->files([$book['id']]);
        if ($book === false || $files === []) {
            return null;
        }
        $authors = json_decode($book['authors'], true, flags: JSON_THROW_ON_ERROR);

        return self::spokenItem(
            $item,
            $book,
            $authors === [] ? null : implode(', ', $authors),
            array_map(static fn (array $file): SpokenFile => self::spokenFile($file, $item), $files),
            $this->timelines->chapters($files),
        );
    }

    private function episode(PublicId $item): ?SpokenItem
    {
        $file = $this->episodes->file($item);

        return $file === null
            ? null
            : self::spokenItem($item, $file, $file['show_title'], [self::spokenFile($file, $item)], $this->episodes->chapters($file['id'], $file['length_ms']));
    }

    /**
     * @param array{library_id: string, title: string, cover: ?string, ...} $row
     * @param list<SpokenFile>                                              $files
     * @param list<Chapter>                                                 $chapters
     */
    private static function spokenItem(PublicId $item, array $row, ?string $byline, array $files, array $chapters): SpokenItem
    {
        return new SpokenItem(
            publicId: $item,
            libraryId: Uuid::fromString($row['library_id']),
            title: $row['title'],
            byline: $byline,
            cover: $row['cover'] === null ? null : PublicId::fromString($row['cover']),
            files: $files,
            chapters: array_map(static fn (Chapter $chapter): SpokenChapter => new SpokenChapter($chapter->title, $chapter->start, $chapter->end), $chapters),
        );
    }

    /** @param array{public_id: string, library_id: string, path: string, hash: string, length_ms: int, codec: ?string, stream_index: ?int, channels: ?int, ...} $file */
    private static function spokenFile(array $file, PublicId $item): SpokenFile
    {
        return new SpokenFile(
            publicId: PublicId::fromString($file['public_id']),
            item: $item,
            libraryId: Uuid::fromString($file['library_id']),
            path: $file['path'],
            lengthMs: $file['length_ms'],
            codec: $file['codec'],
            streamIndex: $file['stream_index'],
            channels: $file['channels'],
            sourceHash: $file['hash'],
        );
    }
}
