<?php

declare(strict_types=1);

namespace App\Tests\Functional\Books;

use App\Auth\Domain\Model\User;
use App\Books\Domain\Model\Book;
use App\Books\Domain\Model\BookFile;
use App\Books\Domain\Repository\BookRepositoryInterface;
use App\Books\Domain\Service\BookText;
use App\Books\Domain\ValueObject\BookCondition;
use App\Books\Domain\ValueObject\BookFacts;
use App\Books\Domain\ValueObject\BookLayout;
use App\Books\Domain\ValueObject\Chapter;
use App\Books\Domain\ValueObject\FileContents;
use App\Books\Domain\ValueObject\Place;
use App\Books\Domain\ValueObject\Section;
use App\Books\Domain\ValueObject\SectionText;
use App\Library\Application\Port\LibraryAccessPortInterface;
use App\Library\Domain\Model\Library;
use App\Library\Domain\Repository\LibraryRepositoryInterface;
use App\Library\Domain\ValueObject\LibraryPath;
use App\Library\Domain\ValueObject\LibrarySlug;
use App\Library\Domain\ValueObject\LibraryType;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\FilesystemType;
use App\Transcode\Application\Port\Document\PreparedBooksInterface;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/** Stores books as an import would. Without a folder of its own the library has no files on disk. */
trait BuildsBookLibrary
{
    private function library(?string $folder = null, User ...$members): Library
    {
        $slug = 'books-' . (random_bytes(4) |> bin2hex(...));
        $library = Library::create('Books', new LibrarySlug($slug), new LibraryPath($folder ?? '/media/' . $slug), LibraryType::Book, FilesystemType::Local);
        static::getContainer()->get(LibraryRepositoryInterface::class)->save($library);
        foreach ($members as $member) {
            static::getContainer()->get(LibraryAccessPortInterface::class)->grant(Uuid::fromString($member->getId()->toString()), $library->getId());
        }

        return $library;
    }

    /**
     * A book with one file, whose sections have these texts.
     *
     * @param list<string>  $sections
     * @param list<Chapter> $chapters
     */
    private function book(Library $library, BookFacts $facts, array $sections = ['Fyret blinkede to gange.'], array $chapters = [], ?Place $backMatter = null): Book
    {
        $book = Book::create($library->getId(), $facts);
        $this->bookRepository()->add($book);
        $this->bookFile($book, ($facts->title ?? 'book') . '.epub', $sections, $chapters, $backMatter);

        return $book;
    }

    /**
     * @param list<string|SectionText> $sections
     * @param list<Chapter>            $chapters
     */
    private function bookFile(
        Book $book,
        string $name,
        array $sections,
        array $chapters = [],
        ?Place $backMatter = null,
        BookCondition $condition = BookCondition::Readable,
        ?Uuid $cover = null,
        bool $available = true,
        ?string $identifier = null,
        int $rules = PreparedBooksInterface::VERSION,
        ?string $hash = null,
        int $size = 1000,
        int $modifiedAt = 1_798_500_000,
    ): BookFile {
        $texts = array_map(static fn (string|SectionText $section): SectionText => is_string($section) ? new SectionText($section) : $section, $sections);
        $path = $this->connection()->fetchOne('SELECT path FROM libraries WHERE id = ?', [$book->getLibraryId()->toString()]) . '/' . $name;
        $hash ??= random_bytes(8) |> bin2hex(...);
        $isReadable = $condition === BookCondition::Readable;
        $file = BookFile::create($book->getId(), $book->getLibraryId(), $path, $name, $hash, $size, new FileContents(
            $condition,
            $book->getFacts(),
            $identifier,
            $isReadable
                ? new BookLayout(array_map(static fn (SectionText $text): Section => new Section(mb_strlen($text->text)), $texts), $chapters, $backMatter)
                : new BookLayout(),
            $isReadable ? BookText::digest($texts) : null,
            $isReadable ? BookText::numbering($texts) : null,
            $rules,
            $cover,
        ));
        $this->bookRepository()->addFile($file);
        $this->bookRepository()->replaceText($file, $isReadable ? $texts : []);
        $this->connection()->insert('library_file_index', [
            'id' => Uuid::v7()->toString(),
            'library_id' => $book->getLibraryId()->toString(),
            'path' => $path,
            'hash' => $hash,
            'size' => $size,
            'extension' => 'epub',
            'modified_at' => $modifiedAt,
            'discovered_at' => '2026-12-29 12:00:00+00',
            'available' => $available,
        ], ['available' => ParameterType::BOOLEAN]);

        return $file;
    }

    /** What a scan records when the files of a book are gone. */
    private function removeFilesOf(Book $book): void
    {
        $this->connection()->executeStatement(
            'UPDATE library_file_index known SET available = FALSE FROM book_files file WHERE file.path = known.path AND file.library_id = known.library_id AND file.book_id = ?',
            [$book->getId()->toString()],
        );
    }

    private function bookRepository(): BookRepositoryInterface
    {
        return static::getContainer()->get(BookRepositoryInterface::class);
    }

    private function connection(): Connection
    {
        return static::getContainer()->get(Connection::class);
    }

    /** @return array<array-key, mixed> the `data` of an answer */
    private function read(string $path, User $member): array
    {
        return $this->assertJsonResponse($this->authenticatedRequest('GET', $path, $member), 200, 'data')['data'];
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<array-key, mixed> the `data` of an answer
     */
    private function send(string $method, string $path, User $member, array $body, int $status = 200): array
    {
        return $this->assertJsonResponse($this->authenticatedRequest($method, $path, $member, $body), $status, 'data')['data'];
    }
}
