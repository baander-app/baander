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
use Doctrine\DBAL\Connection;

/** The audiobooks as a player needs them: the files that are there, in playing order. */
final readonly class PlayableBooks implements SpokenItemsInterface
{
    public function __construct(
        private Connection $connection,
        private BookTimelineQuery $timelines,
    ) {}

    #[\Override]
    public function libraryOf(PublicId $item): ?Uuid
    {
        $library = $this->connection->fetchOne('SELECT library_id FROM audiobooks WHERE public_id = :item', ['item' => $item->toString()]);

        return $library === false ? null : Uuid::fromString($library);
    }

    #[\Override]
    public function item(PublicId $item): ?SpokenItem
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

        return new SpokenItem(
            publicId: $item,
            libraryId: Uuid::fromString($book['library_id']),
            title: $book['title'],
            byline: $authors === [] ? null : implode(', ', $authors),
            cover: $book['cover'] === null ? null : PublicId::fromString($book['cover']),
            files: array_map(static fn (array $file): SpokenFile => self::spokenFile($file, $item), $files),
            chapters: array_map(
                static fn (Chapter $chapter): SpokenChapter => new SpokenChapter($chapter->title, $chapter->start, $chapter->end),
                $this->timelines->chapters($files),
            ),
        );
    }

    #[\Override]
    public function file(PublicId $file): ?SpokenFile
    {
        $row = $this->timelines->file($file);

        return $row === null ? null : self::spokenFile($row, PublicId::fromString($row['book_public_id']));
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
