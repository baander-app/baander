<?php

declare(strict_types=1);

namespace App\SpokenAudio\Infrastructure\Doctrine\Repository;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Domain\Model\Audiobook;
use App\SpokenAudio\Domain\Model\AudiobookFile;
use App\SpokenAudio\Domain\Model\AudiobookFileState;
use App\SpokenAudio\Domain\Model\AudiobookState;
use App\SpokenAudio\Domain\Repository\AudiobookRepositoryInterface;
use App\SpokenAudio\Domain\ValueObject\AudioCondition;
use App\SpokenAudio\Domain\ValueObject\AudioFileContents;
use App\SpokenAudio\Domain\ValueObject\AudioTags;
use App\SpokenAudio\Domain\ValueObject\BookFacts;
use App\SpokenAudio\Domain\ValueObject\BookField;
use App\SpokenAudio\Domain\ValueObject\Chapter;
use App\SpokenAudio\Infrastructure\Doctrine\Entity\AudiobookChapterEntity;
use App\SpokenAudio\Infrastructure\Doctrine\Entity\AudiobookEntity;
use App\SpokenAudio\Infrastructure\Doctrine\Entity\AudiobookFileEntity;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/** Rows are inserted through the unit of work and detached; every update is one DQL statement on its ID. */
#[AsAlias(AudiobookRepositoryInterface::class)]
final readonly class AudiobookRepository implements AudiobookRepositoryInterface
{
    /** Keeps the lock of a library's audiobooks apart from the other advisory locks. */
    private const int LIBRARY_LOCK_SEED = 20261230000000;

    public function __construct(private EntityManagerInterface $entityManager) {}

    #[\Override]
    public function lockLibrary(Uuid $libraryId): void
    {
        $connection = $this->entityManager->getConnection();
        if (!$connection->isTransactionActive()) {
            throw new LogicException('Lock a library\'s audiobooks inside the transaction that writes them.');
        }
        // Before any row below the library: a deletion of the library holds its row while the cascades
        // wait for them, and this writer's foreign-key checks would then wait for the deletion.
        $connection->executeQuery('SELECT 1 FROM libraries WHERE id = :library FOR KEY SHARE', ['library' => $libraryId->toString()])->free();
        // SQL because DQL has no advisory lock. A book that does not exist yet has no row to lock, and
        // what makes files one book is no key a unique index could hold.
        $connection->executeQuery(
            'SELECT pg_advisory_xact_lock(hashtextextended(:library, ' . self::LIBRARY_LOCK_SEED . '))',
            ['library' => $libraryId->toString()],
        )->free();
    }

    #[\Override]
    public function find(Uuid $id): ?Audiobook
    {
        return $this->books('b.id = :id', ['id' => $id->toString()])[0] ?? null;
    }

    #[\Override]
    public function findByPublicId(PublicId $publicId): ?Audiobook
    {
        return $this->books('b.publicId = :id', ['id' => $publicId->toString()])[0] ?? null;
    }

    #[\Override]
    public function findByIds(array $ids): array
    {
        $books = $ids === [] ? [] : $this->books('b.id IN (:ids)', ['ids' => $ids]);

        return array_combine(array_map(static fn (Audiobook $book): string => $book->getId()->toString(), $books), $books);
    }

    #[\Override]
    public function findFilesLike(Uuid $libraryId, array $paths, array $hashes = [], array $audioHashes = []): array
    {
        $given = array_filter(['path' => $paths, 'hash' => $hashes, 'audioHash' => $audioHashes]);
        if ($given === []) {
            return [];
        }
        $conditions = array_map(static fn (string $field): string => "f.{$field} IN (:{$field})", array_keys($given));

        return $this->files('f.libraryId = :library AND (' . implode(' OR ', $conditions) . ')', ['library' => $libraryId->toString(), ...$given]);
    }

    #[\Override]
    public function findFilesInFolders(Uuid $libraryId, array $importFolders): array
    {
        return $importFolders === [] ? [] : $this->files(
            'f.libraryId = :library AND f.importFolder IN (:folders)',
            ['library' => $libraryId->toString(), 'folders' => $importFolders],
        );
    }

    #[\Override]
    public function findFilesOfBooks(array $bookIds): array
    {
        return $bookIds === [] ? [] : $this->files('f.bookId IN (:books)', ['books' => $bookIds]);
    }

    #[\Override]
    public function findFoldersWithBooksBelow(Uuid $libraryId, array $folders): array
    {
        // SQL because DQL cannot select from a list of values. In the bytewise order of the index, which
        // these operators use, everything below a folder lies between it with a slash and with a zero, the next character.
        return $folders === [] ? [] : $this->entityManager->getConnection()->fetchFirstColumn(
            <<<'SQL'
                SELECT asked.folder
                FROM jsonb_array_elements_text(CAST(:folders AS jsonb)) AS asked (folder)
                WHERE EXISTS (
                    SELECT 1 FROM audiobook_files file
                    WHERE file.library_id = :library
                        AND file.import_folder ~>=~ (asked.folder || '/') AND file.import_folder ~<~ (asked.folder || '0')
                )
                SQL,
            ['library' => $libraryId->toString(), 'folders' => $folders],
            ['folders' => Types::JSON],
        );
    }

    #[\Override]
    public function findChapters(array $fileIds): array
    {
        $rows = $fileIds === [] ? [] : $this->entityManager
            ->createQuery('SELECT c FROM ' . AudiobookChapterEntity::class . ' c WHERE c.fileId IN (:files) ORDER BY c.fileId, c.position')
            ->setParameter('files', $fileIds)
            ->getArrayResult();
        $chapters = [];
        foreach ($rows as $row) {
            $chapters[$row['fileId']->toString()][] = new Chapter($row['title'], (int) $row['startMs'], (int) $row['endMs']);
        }

        return $chapters;
    }

    #[\Override]
    public function add(Audiobook $book): void
    {
        $this->insert(new AudiobookEntity($book->getState()));
    }

    #[\Override]
    public function save(Audiobook $book): void
    {
        $state = $book->getState();
        $facts = $state->facts;
        $keys = AudiobookEntity::keys($facts);
        $this->entityManager->createQuery(
            'UPDATE ' . AudiobookEntity::class . ' b SET b.title = :title, b.subtitle = :subtitle, b.authors = :authors, b.narrators = :narrators,'
            . ' b.series = :series, b.seriesPlace = :place, b.publishedYear = :year, b.publisher = :publisher, b.description = :description,'
            . ' b.asin = :asin, b.isbn = :isbn, b.described = :described, b.lockedFields = :locked, b.lengthMs = :length,'
            . ' b.coverImageId = :cover, b.coverHash = :coverHash, b.searchKey = :searchKey, b.authorKeys = :authorKeys, b.seriesKey = :seriesKey,'
            . ' b.updatedAt = :updated WHERE b.id = :id',
        )
            ->setParameter('title', $facts->title)
            ->setParameter('subtitle', $facts->subtitle)
            ->setParameter('authors', $facts->authors, Types::JSON)
            ->setParameter('narrators', $facts->narrators, Types::JSON)
            ->setParameter('series', $facts->series)
            ->setParameter('place', $facts->place)
            ->setParameter('year', $facts->year, Types::INTEGER)
            ->setParameter('publisher', $facts->publisher)
            ->setParameter('description', $facts->description)
            ->setParameter('asin', $facts->asin)
            ->setParameter('isbn', $facts->isbn)
            ->setParameter('described', $state->described->toArray(), Types::JSON)
            ->setParameter('locked', array_column($state->lockedFields, 'value'), Types::JSON)
            ->setParameter('length', $state->length, Types::BIGINT)
            ->setParameter('cover', $state->coverImageId?->toString())
            ->setParameter('coverHash', $state->coverHash)
            ->setParameter('searchKey', $keys['search'])
            ->setParameter('authorKeys', $keys['authors'], Types::JSON)
            ->setParameter('seriesKey', $keys['series'])
            ->setParameter('updated', $state->updatedAt, Types::DATETIME_IMMUTABLE)
            ->setParameter('id', $state->id->toString())
            ->execute();
    }

    #[\Override]
    public function remove(Audiobook $book): void
    {
        $this->delete(AudiobookEntity::class, $book->getId());
    }

    #[\Override]
    public function addFile(AudiobookFile $file): void
    {
        $this->insert(new AudiobookFileEntity($file));
    }

    #[\Override]
    public function saveFile(AudiobookFile $file): void
    {
        $state = $file->getState();
        $contents = $state->contents;
        $this->entityManager->createQuery(
            'UPDATE ' . AudiobookFileEntity::class . ' f SET f.bookId = :book, f.path = :path, f.relativePath = :relative, f.importFolder = :folder,'
            . ' f.hash = :hash, f.audioHash = :audioHash, f.size = :size, f.condition = :condition, f.lengthMs = :length, f.codec = :codec,'
            . ' f.streamIndex = :stream, f.channels = :channels, f.hasCover = :hasCover, f.tags = :tags, f.placed = :placed, f.position = :position,'
            . ' f.updatedAt = :updated WHERE f.id = :id',
        )
            ->setParameter('book', $state->bookId->toString())
            ->setParameter('path', $state->path)
            ->setParameter('relative', $state->relativePath)
            ->setParameter('folder', $file->getImportFolder())
            ->setParameter('hash', $state->hash)
            ->setParameter('audioHash', $contents->audioHash)
            ->setParameter('size', $state->size, Types::BIGINT)
            ->setParameter('condition', $contents->condition->value)
            ->setParameter('length', $contents->length, Types::BIGINT)
            ->setParameter('codec', $contents->codec)
            ->setParameter('stream', $contents->streamIndex, Types::INTEGER)
            ->setParameter('channels', $contents->channels, Types::INTEGER)
            ->setParameter('hasCover', $contents->hasCover, Types::BOOLEAN)
            ->setParameter('tags', $contents->tags->toArray(), Types::JSON)
            ->setParameter('placed', $state->placed, Types::BOOLEAN)
            ->setParameter('position', $state->position, Types::INTEGER)
            ->setParameter('updated', $state->updatedAt, Types::DATETIME_IMMUTABLE)
            ->setParameter('id', $state->id->toString())
            ->execute();
    }

    #[\Override]
    public function removeFile(AudiobookFile $file): void
    {
        $this->delete(AudiobookFileEntity::class, $file->getId());
    }

    #[\Override]
    public function replaceChapters(AudiobookFile $file, array $chapters): void
    {
        $this->entityManager->createQuery('DELETE FROM ' . AudiobookChapterEntity::class . ' c WHERE c.fileId = :file')
            ->setParameter('file', $file->getId()->toString())
            ->execute();
        // SQL because the unit of work would insert the chapters of a file one statement each.
        $this->entityManager->getConnection()->executeStatement(
            <<<'SQL'
                INSERT INTO audiobook_chapters (file_id, position, title, start_ms, end_ms)
                SELECT :file, chapter.number, chapter.value ->> 'title', CAST(chapter.value ->> 'start' AS bigint), CAST(chapter.value ->> 'end' AS bigint)
                FROM jsonb_array_elements(CAST(:chapters AS jsonb)) WITH ORDINALITY AS chapter (value, number)
                SQL,
            ['file' => $file->getId()->toString(), 'chapters' => $chapters],
            ['chapters' => Types::JSON],
        );
    }

    private function insert(object $row): void
    {
        $this->entityManager->persist($row);
        $this->entityManager->flush();
        $this->entityManager->detach($row);
    }

    /** @param class-string $entity */
    private function delete(string $entity, Uuid $id): void
    {
        $this->entityManager->createQuery("DELETE FROM {$entity} e WHERE e.id = :id")
            ->setParameter('id', $id->toString())
            ->execute();
    }

    /**
     * @param array<string, string|list<string>> $parameters
     *
     * @return list<Audiobook>
     */
    private function books(string $condition, array $parameters): array
    {
        $rows = $this->entityManager->createQuery('SELECT b FROM ' . AudiobookEntity::class . ' b WHERE ' . $condition)
            ->setParameters($parameters)
            ->getArrayResult();

        return array_map(static fn (array $row): Audiobook => Audiobook::reconstitute(new AudiobookState(
            id: $row['id'],
            publicId: PublicId::fromString($row['publicId']),
            libraryId: $row['libraryId'],
            facts: new BookFacts(
                title: $row['title'],
                subtitle: $row['subtitle'],
                authors: $row['authors'],
                narrators: $row['narrators'],
                series: $row['series'],
                place: $row['seriesPlace'],
                year: $row['publishedYear'],
                publisher: $row['publisher'],
                description: $row['description'],
                asin: $row['asin'],
                isbn: $row['isbn'],
            ),
            described: BookFacts::fromArray($row['described']),
            lockedFields: array_map(BookField::from(...), $row['lockedFields']),
            length: (int) $row['lengthMs'],
            coverImageId: $row['coverImageId'],
            coverHash: $row['coverHash'],
            createdAt: $row['createdAt'],
            updatedAt: $row['updatedAt'],
        )), array_values($rows));
    }

    /**
     * @param array<string, string|list<string>> $parameters
     *
     * @return list<AudiobookFile>
     */
    private function files(string $condition, array $parameters): array
    {
        $rows = $this->entityManager
            ->createQuery('SELECT f FROM ' . AudiobookFileEntity::class . ' f WHERE ' . $condition . ' ORDER BY f.createdAt ASC, f.id ASC')
            ->setParameters($parameters)
            ->getArrayResult();

        return array_map(static fn (array $row): AudiobookFile => AudiobookFile::reconstitute(new AudiobookFileState(
            id: $row['id'],
            publicId: PublicId::fromString($row['publicId']),
            bookId: $row['bookId'],
            libraryId: $row['libraryId'],
            path: $row['path'],
            relativePath: $row['relativePath'],
            hash: $row['hash'],
            size: (int) $row['size'],
            contents: new AudioFileContents(
                condition: AudioCondition::from($row['condition']),
                audioHash: $row['audioHash'],
                length: (int) $row['lengthMs'],
                codec: $row['codec'],
                streamIndex: $row['streamIndex'],
                channels: $row['channels'],
                hasCover: $row['hasCover'],
                tags: AudioTags::fromArray($row['tags']),
            ),
            placed: $row['placed'],
            position: $row['position'],
            createdAt: $row['createdAt'],
            updatedAt: $row['updatedAt'],
        )), array_values($rows));
    }
}
