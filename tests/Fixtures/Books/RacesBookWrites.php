<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Books;

use App\Books\Domain\Model\Book;
use App\Books\Domain\Model\BookFile;
use App\Books\Domain\ValueObject\BookCondition;
use App\Books\Domain\ValueObject\BookFacts;
use App\Books\Domain\ValueObject\FileContents;
use App\Books\Infrastructure\Doctrine\Repository\BookRepository;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Catalog\ArtistImportIdentityRace;
use App\Tests\Fixtures\Party\PartyRaceChild;
use App\Tests\Fixtures\Party\RacesAccountDeletion;
use App\Tests\Support\FixtureTables;
use App\Transcode\Application\Port\Document\PreparedBooksInterface;
use Doctrine\ORM\EntityManager;

/** A member and two books of one library, over which writes in Books race each other and an account deletion. */
trait RacesBookWrites
{
    use RacesAccountDeletion {
        setUp as private setUpRace;
    }

    private EntityManager $reading;

    /** @var array{id: Uuid, publicId: string, email: string} */
    private array $member;

    /** @var array{Book, Book} in the order of their IDs, each with a file that is named after it */
    private array $books;

    protected function setUp(): void
    {
        $this->setUpRace();
        FixtureTables::copy($this->observer, ['books', 'book_files', 'book_section_texts', 'book_passages', 'library_file_index', 'book_positions', 'book_marks', 'book_loves']);
        foreach (['book_positions', 'book_marks', 'book_loves'] as $table) {
            $this->observer->executeStatement(
                "ALTER TABLE {$table} ADD CONSTRAINT fk_{$table}_user_id FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE",
            );
        }
        $this->reading = ArtistImportIdentityRace::entityManager($this->writer);
        $this->member = $this->user('Ghita Nørby');
        $library = Uuid::v7();
        $this->books = [Book::create($library, new BookFacts('Fyrmesteren')), Book::create($library, new BookFacts('Havnefogeden'))];
        self::assertLessThan($this->books[1]->getId()->toString(), $this->books[0]->getId()->toString());
        $repository = new BookRepository($this->reading);
        foreach ($this->books as $book) {
            $title = (string) $book->getFacts()->title;
            $repository->add($book);
            $repository->addFile(BookFile::create($book->getId(), $library, "/media/{$title}.epub", "{$title}.epub", $title, 1000, new FileContents(
                BookCondition::Readable,
                $book->getFacts(),
                numbering: ReadableBookFiles::numbering(),
                rules: PreparedBooksInterface::VERSION,
            )));
        }
    }

    /** @return array{process: resource, output: resource, application: string} a child that runs a command of book-write.php */
    private function startWrite(string $command, string ...$arguments): array
    {
        $child = PartyRaceChild::start('../Books/book-write.php', 'book_write_', $this->schema, $command, ...$arguments);
        $this->children[] = $child;

        return $child;
    }

    /** @return array{process: resource, output: resource, application: string} */
    private function startJoin(Book $book, Book $joined): array
    {
        return $this->startWrite('join', $book->getPublicId()->toString(), $joined->getPublicId()->toString());
    }

    private function storePosition(Book $book, int $character, ?Uuid $member = null): void
    {
        $this->writer->insert('book_positions', [
            'user_id' => ($member ?? $this->member['id'])->toString(),
            'book_id' => $book->getId()->toString(),
            ...self::place($character),
            'characters_before' => $character,
            'observed_at' => '2026-12-01 10:00:00+00',
        ]);
    }

    /** @return string the mark's ID */
    private function storeMark(Book $book, int $character, ?Uuid $member = null, ?string $id = null, ?string $color = null): string
    {
        $id ??= Uuid::v7()->toString();
        $this->writer->insert('book_marks', [
            'id' => $id,
            'public_id' => new PublicId()->toString(),
            'user_id' => ($member ?? $this->member['id'])->toString(),
            'book_id' => $book->getId()->toString(),
            ...self::place($character),
            'color' => $color,
            'text' => $color === null ? null : 'Fyret',
            'passage' => $color === null ? null : 'Fyret',
            'created_at' => '2026-12-01 10:00:00+00',
            'updated_at' => '2026-12-01 10:00:00+00',
        ]);

        return $id;
    }

    /** @return array<string, int|string> */
    private static function place(int $character): array
    {
        return ['numbering' => ReadableBookFiles::numbering(), 'section' => 1, 'char_index' => $character, 'text_before' => '', 'text_after' => ''];
    }

    /** @return list<list<mixed>> member, book and character, in the order of these */
    private function rowsOf(string $table): array
    {
        return $this->observer->fetchAllNumeric("SELECT user_id, book_id, char_index FROM {$table} ORDER BY user_id, book_id, char_index");
    }
}
