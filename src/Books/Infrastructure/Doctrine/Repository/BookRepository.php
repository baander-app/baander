<?php

declare(strict_types=1);

namespace App\Books\Infrastructure\Doctrine\Repository;

use App\Books\Domain\Model\Book;
use App\Books\Domain\Model\BookFile;
use App\Books\Domain\Model\BookFileState;
use App\Books\Domain\Model\BookState;
use App\Books\Domain\Repository\BookRepositoryInterface;
use App\Books\Domain\Service\SearchPassages;
use App\Books\Domain\ValueObject\BookCondition;
use App\Books\Domain\ValueObject\BookFacts;
use App\Books\Domain\ValueObject\BookField;
use App\Books\Domain\ValueObject\BookLayout;
use App\Books\Domain\ValueObject\FileContents;
use App\Books\Infrastructure\Doctrine\Entity\BookEntity;
use App\Books\Infrastructure\Doctrine\Entity\BookFileEntity;
use App\Books\Infrastructure\Doctrine\Entity\BookPassageEntity;
use App\Books\Infrastructure\Doctrine\Entity\BookSectionTextEntity;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Infrastructure\Doctrine\IndexedText;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/** Rows are inserted through the unit of work and detached; every update is one DQL statement on its ID. */
#[AsAlias(BookRepositoryInterface::class)]
final readonly class BookRepository implements BookRepositoryInterface
{
    /** Keeps the lock of a library's books apart from the other advisory locks. */
    private const int LIBRARY_LOCK_SEED = 20261231200000;

    /** Of text that one statement brings to the database, in bytes: a book can have many megabytes. */
    private const int STATEMENT_BYTES = 1_048_576;

    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    #[\Override]
    public function lockLibrary(Uuid $libraryId): void
    {
        $connection = $this->entityManager->getConnection();
        if (!$connection->isTransactionActive()) {
            throw new LogicException('Lock a library\'s books inside the transaction that writes them.');
        }
        // Before any row below the library: a deletion of the library holds its row while the cascades wait for
        // them, and this writer's foreign-key checks would then wait for the deletion.
        $connection->executeQuery('SELECT 1 FROM libraries WHERE id = :library FOR KEY SHARE', ['library' => $libraryId->toString()])->free();
        // SQL because DQL has no advisory lock. A book that does not exist yet has no row to lock, and what makes
        // two files one book is no key a unique index could hold, since an administrator can decide otherwise.
        $connection->executeQuery(
            'SELECT pg_advisory_xact_lock(hashtextextended(:library, ' . self::LIBRARY_LOCK_SEED . '))',
            ['library' => $libraryId->toString()],
        )->free();
    }

    #[\Override]
    public function find(Uuid $id): ?Book
    {
        return $this->book('b.id = :id', $id->toString());
    }

    #[\Override]
    public function findByPublicId(PublicId $publicId): ?Book
    {
        return $this->book('b.publicId = :id', $publicId->toString());
    }

    #[\Override]
    public function findFilesByPaths(Uuid $libraryId, array $paths): array
    {
        if ($paths === []) {
            return [];
        }
        $files = $this->files('f.libraryId = :library AND f.path IN (:paths)', ['library' => $libraryId->toString(), 'paths' => $paths]);

        return array_combine(array_map(static fn (BookFile $file): string => $file->getPath(), $files), $files);
    }

    #[\Override]
    public function findFilesByHashes(Uuid $libraryId, array $hashes): array
    {
        return $hashes === [] ? [] : $this->files('f.libraryId = :library AND f.hash IN (:hashes)', ['library' => $libraryId->toString(), 'hashes' => $hashes]);
    }

    #[\Override]
    public function findFilesByText(Uuid $libraryId, string $textDigest): array
    {
        return $this->files('f.libraryId = :library AND f.textDigest = :digest', ['library' => $libraryId->toString(), 'digest' => $textDigest]);
    }

    #[\Override]
    public function findFilesOfBook(Uuid $bookId): array
    {
        return $this->files('f.bookId = :book', ['book' => $bookId->toString()]);
    }

    #[\Override]
    public function add(Book $book): void
    {
        $this->insert(new BookEntity($book->getState()));
    }

    #[\Override]
    public function save(Book $book): void
    {
        $state = $book->getState();
        $keys = BookEntity::keys($state->facts);
        $this->entityManager->createQuery(
            'UPDATE ' . BookEntity::class . ' b SET b.title = :title, b.authors = :authors, b.series = :series, b.seriesNumber = :number, b.publishedYear = :year,'
            . ' b.publisher = :publisher, b.language = :language, b.description = :description, b.lockedFields = :locked,'
            . ' b.titleKey = :titleKey, b.authorKeys = :authorKeys, b.seriesKey = :seriesKey, b.searchKey = :searchKey, b.updatedAt = :updated WHERE b.id = :id',
        )
            ->setParameter('title', $state->facts->title)
            ->setParameter('authors', $state->facts->authors, Types::JSON)
            ->setParameter('series', $state->facts->series)
            ->setParameter('number', $state->facts->number)
            ->setParameter('year', $state->facts->year, Types::INTEGER)
            ->setParameter('publisher', $state->facts->publisher)
            ->setParameter('language', $state->facts->language)
            ->setParameter('description', $state->facts->description)
            ->setParameter('locked', array_column($state->lockedFields, 'value'), Types::JSON)
            ->setParameter('titleKey', $keys['title'])
            ->setParameter('authorKeys', $keys['authors'], Types::JSON)
            ->setParameter('seriesKey', $keys['series'])
            ->setParameter('searchKey', $keys['search'])
            ->setParameter('updated', $state->updatedAt, Types::DATETIME_IMMUTABLE)
            ->setParameter('id', $state->id->toString())
            ->execute();
    }

    #[\Override]
    public function remove(Book $book): void
    {
        $this->entityManager->createQuery('DELETE FROM ' . BookEntity::class . ' b WHERE b.id = :id')
            ->setParameter('id', $book->getId()->toString())
            ->execute();
    }

    #[\Override]
    public function addFile(BookFile $file): void
    {
        $this->insert(new BookFileEntity($file->getState()));
    }

    #[\Override]
    public function saveFile(BookFile $file): void
    {
        $state = $file->getState();
        $contents = $state->contents;
        $this->entityManager->createQuery(
            'UPDATE ' . BookFileEntity::class . ' f SET f.bookId = :book, f.path = :path, f.relativePath = :relative, f.hash = :hash, f.size = :size, f.placed = :placed,'
            . ' f.condition = :condition, f.stated = :stated, f.identifier = :identifier, f.textDigest = :digest, f.numbering = :numbering, f.layout = :layout,'
            . ' f.characterCount = :characters, f.rulesVersion = :rules, f.coverImageId = :cover, f.updatedAt = :updated WHERE f.id = :id',
        )
            ->setParameter('book', $state->bookId->toString())
            ->setParameter('path', $state->path)
            ->setParameter('relative', $state->relativePath)
            ->setParameter('hash', $state->hash)
            ->setParameter('size', $state->size, Types::BIGINT)
            ->setParameter('placed', $state->isPlaced, Types::BOOLEAN)
            ->setParameter('condition', $contents->condition->value)
            ->setParameter('stated', $contents->stated->toArray(), Types::JSON)
            ->setParameter('identifier', $contents->identifier)
            ->setParameter('digest', $contents->textDigest)
            ->setParameter('numbering', $contents->numbering)
            ->setParameter('layout', $contents->layout->toArray(), Types::JSON)
            ->setParameter('characters', $contents->layout->characterCount(), Types::INTEGER)
            ->setParameter('rules', $contents->rules, Types::INTEGER)
            ->setParameter('cover', $contents->coverImageId?->toString())
            ->setParameter('updated', $state->updatedAt, Types::DATETIME_IMMUTABLE)
            ->setParameter('id', $state->id->toString())
            ->execute();
    }

    #[\Override]
    public function removeFile(BookFile $file): void
    {
        $this->entityManager->createQuery('DELETE FROM ' . BookFileEntity::class . ' f WHERE f.id = :id')
            ->setParameter('id', $file->getId()->toString())
            ->execute();
    }

    #[\Override]
    public function replaceText(BookFile $file, array $sections): void
    {
        foreach ([BookPassageEntity::class, BookSectionTextEntity::class] as $former) {
            $this->entityManager->createQuery("DELETE FROM {$former} t WHERE t.fileId = :file")->setParameter('file', $file->getId()->toString())->execute();
        }
        $texts = [];
        $passages = [];
        $bytes = 0;
        foreach ($sections as $index => $section) {
            $texts[] = [$index + 1, $section->text, $section->blocks];
            $bytes += strlen($section->text);
            foreach (SearchPassages::of($section) as $passage) {
                $passages[] = [$index + 1, $passage->start, $passage->end, $text = IndexedText::of($passage->text->text)];
                $bytes += strlen($text);
                if ($bytes >= self::STATEMENT_BYTES) {
                    $this->storeText($file->getId(), $texts, $passages);
                    [$texts, $passages, $bytes] = [[], [], 0];
                }
            }
        }
        $this->storeText($file->getId(), $texts, $passages);
    }

    /**
     * SQL because the unit of work would insert the rows of a book one statement each.
     *
     * @param list<array{int, string, list<int>}>   $texts    number, text and blocks of each section
     * @param list<array{int, int, int, string}> $passages section, start, end and text of each passage
     */
    private function storeText(Uuid $file, array $texts, array $passages): void
    {
        foreach ([
            'INSERT INTO book_section_texts (file_id, section, text, blocks)'
                . ' SELECT :file, CAST(stored.value ->> 0 AS integer), stored.value ->> 1, stored.value -> 2 FROM jsonb_array_elements(CAST(:rows AS jsonb)) AS stored (value)' => $texts,
            'INSERT INTO book_passages (file_id, section, start_index, end_index, text)'
                . ' SELECT :file, CAST(stored.value ->> 0 AS integer), CAST(stored.value ->> 1 AS integer), CAST(stored.value ->> 2 AS integer), stored.value ->> 3'
                . ' FROM jsonb_array_elements(CAST(:rows AS jsonb)) AS stored (value)' => $passages,
        ] as $insert => $rows) {
            if ($rows !== []) {
                $this->entityManager->getConnection()->executeStatement($insert, ['file' => $file->toString(), 'rows' => $rows], ['rows' => Types::JSON]);
            }
        }
    }

    private function insert(object $row): void
    {
        $this->entityManager->persist($row);
        $this->entityManager->flush();
        $this->entityManager->detach($row);
    }

    private function book(string $condition, string $id): ?Book
    {
        $row = $this->entityManager->createQuery('SELECT b FROM ' . BookEntity::class . ' b WHERE ' . $condition)
            ->setParameter('id', $id)
            ->getArrayResult()[0] ?? null;

        return $row === null ? null : Book::reconstitute(new BookState(
            id: $row['id'],
            publicId: PublicId::fromString($row['publicId']),
            libraryId: $row['libraryId'],
            facts: new BookFacts(
                title: $row['title'],
                authors: $row['authors'],
                series: $row['series'],
                number: $row['seriesNumber'],
                year: $row['publishedYear'],
                publisher: $row['publisher'],
                language: $row['language'],
                description: $row['description'],
            ),
            lockedFields: array_map(BookField::from(...), $row['lockedFields']),
            createdAt: $row['createdAt'],
            updatedAt: $row['updatedAt'],
        ));
    }

    /**
     * @param array<string, string|list<string>> $parameters
     *
     * @return list<BookFile> the oldest first
     */
    private function files(string $condition, array $parameters): array
    {
        $rows = $this->entityManager
            ->createQuery('SELECT f FROM ' . BookFileEntity::class . ' f WHERE ' . $condition . ' ORDER BY f.createdAt ASC, f.id ASC')
            ->setParameters($parameters)
            ->getArrayResult();

        return array_map(static fn (array $row): BookFile => BookFile::reconstitute(new BookFileState(
            id: $row['id'],
            publicId: PublicId::fromString($row['publicId']),
            bookId: $row['bookId'],
            libraryId: $row['libraryId'],
            path: $row['path'],
            relativePath: $row['relativePath'],
            hash: $row['hash'],
            size: (int) $row['size'],
            isPlaced: $row['placed'],
            contents: new FileContents(
                condition: BookCondition::from($row['condition']),
                stated: BookFacts::fromArray($row['stated']),
                identifier: $row['identifier'],
                layout: BookLayout::fromArray($row['layout']),
                textDigest: $row['textDigest'],
                numbering: $row['numbering'],
                rules: $row['rulesVersion'],
                coverImageId: $row['coverImageId'],
            ),
            createdAt: $row['createdAt'],
            updatedAt: $row['updatedAt'],
        )), array_values($rows));
    }
}
