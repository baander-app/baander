<?php

declare(strict_types=1);

namespace App\Tests\Functional\Books;

use App\Auth\Domain\Model\User;
use App\Books\Domain\Model\Book;
use App\Books\Domain\ValueObject\BookCondition;
use App\Books\Domain\ValueObject\BookFacts;
use App\Books\Domain\ValueObject\Chapter;
use App\Books\Domain\ValueObject\Place;
use App\Library\Domain\Model\Library;
use App\Shared\Domain\Model\PublicId;
use App\Tests\Functional\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class BookCatalogTest extends TestCase
{
    use BuildsBookLibrary;

    private User $member;
    private Library $library;

    protected function setUp(): void
    {
        parent::setUp();
        $this->member = $this->createTestUser();
        $this->library = $this->library(null, $this->member);
    }

    public function testAMemberSeesTheBooksOfTheLibrariesThatTheyCanOpen(): void
    {
        $this->book($this->library, new BookFacts('Fyrmesteren', ['Ghita Nørby'], 'Havnen', '2', 2019, 'Strandforlaget', 'da'));
        $hidden = $this->book($this->library(), new BookFacts('Den lukkede bog'));
        $gone = $this->book($this->library, new BookFacts('Den tabte bog'));
        $this->removeFilesOf($gone);

        $books = $this->read('/api/books', $this->member);

        self::assertCount(1, $books);
        self::assertSame(
            ['Fyrmesteren', ['Ghita Nørby'], 'Havnen', '2', 2019, 'Strandforlaget', 'da', null, 'readable', false, ['progress' => null, 'readAt' => null, 'updatedAt' => null], $this->library->getPublicId()->toString()],
            array_diff_key($books[0], ['publicId' => true]) |> array_values(...),
        );
        self::assertCount(2, $this->read('/api/books', $this->createAdminUser()));
        foreach ([$hidden, $gone] as $book) {
            foreach (['', '/marks', '/files', '/file', '/search?q=fyret'] as $path) {
                self::assertSame(404, $this->authenticatedRequest('GET', $this->path($book) . $path, $this->member)->getStatusCode(), $path);
            }
        }
    }

    public function testABookAnswersWithWhatAReaderNeeds(): void
    {
        $book = $this->book(
            $this->library,
            new BookFacts('Fyrmesteren', description: "Et fyr.\nEn ø."),
            ['Omslag', 'Første aften. Fyret blinkede.', 'Noter'],
            [new Chapter('Første aften', 0, new Place(2, 0)), new Chapter('Del to', 0, null)],
            new Place(3, 0),
        );

        $answer = $this->read($this->path($book), $this->member);

        self::assertSame(["Et fyr.\nEn ø.", false, 40, true], [$answer['description'], $answer['rightToLeft'], $answer['characterCount'], $answer['canDownload']]);
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $answer['revision']);
        self::assertSame([6, 29, 5], array_column($answer['sections'], 'length'));
        self::assertSame(['length' => 6, 'linear' => true, 'size' => null, 'side' => null], $answer['sections'][0]);
        self::assertSame([
            ['title' => 'Første aften', 'depth' => 0, 'place' => ['section' => 2, 'character' => 0]],
            ['title' => 'Del to', 'depth' => 0, 'place' => null],
        ], $answer['chapters']);
        self::assertSame(['section' => 3, 'character' => 0], $answer['backMatter']);
        self::assertSame(['progress' => null, 'readAt' => null, 'updatedAt' => null, 'place' => null], $answer['reading']);
    }

    public function testAProtectedBookIsListedWithItsReasonAndHasNothingToOpen(): void
    {
        $book = Book::create($this->library->getId(), new BookFacts('Den lukkede bog', ['Ove Sprogøe']));
        $this->bookRepository()->add($book);
        $this->bookFile($book, 'locked.epub', [], condition: BookCondition::Protected);

        $answer = $this->read($this->path($book), $this->member);

        self::assertSame(['protected', ['Ove Sprogøe'], null, [], [], 0], [$answer['state'], $answer['authors'], $answer['revision'], $answer['sections'], $answer['chapters'], $answer['characterCount']]);
        $refusal = $this->assertJsonResponse($this->authenticatedRequest('GET', $this->path($book) . '/files', $this->member), 409);
        self::assertSame(['protected', 'This book is protected against copying and cannot be opened.'], [$refusal['error']['details']['reason'], $refusal['error']['message']]);
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function listings(): iterable
    {
        yield 'by title' => ['', ['Ærø', 'Blæst', 'Fyrmesteren', 'Havnefogeden', 'Isvinter']];
        yield 'by title from the end' => ['?sort=title_desc', ['Isvinter', 'Havnefogeden', 'Fyrmesteren', 'Blæst', 'Ærø']];
        yield 'by author, with each series in order' => ['?sort=author_asc', ['Havnefogeden', 'Fyrmesteren', 'Isvinter', 'Ærø', 'Blæst']];
        yield 'the last added first' => ['?sort=added_desc', ['Ærø', 'Blæst', 'Isvinter', 'Fyrmesteren', 'Havnefogeden']];
        yield 'the books of a series by their number' => ['?series=HAVNEN', ['Havnefogeden', 'Fyrmesteren', 'Isvinter']];
        yield 'the books of an author in any spelling' => ['?author=ghita%20noerby', ['Fyrmesteren', 'Havnefogeden', 'Isvinter']];
        yield 'words of the title' => ['?q=aeroe', ['Ærø']];
        yield 'words of the author and the series' => ['?q=havnen%20nørby%20fyr', ['Fyrmesteren']];
        yield 'a page' => ['?limit=2&page=2', ['Fyrmesteren', 'Havnefogeden']];
    }

    /** @param list<string> $expected */
    #[DataProvider('listings')]
    public function testBooksAreListed(string $query, array $expected): void
    {
        $this->shelf();

        self::assertSame($expected, array_column($this->read('/api/books' . $query, $this->member), 'title'));
    }

    public function testAnAnswerCountsAllBooks(): void
    {
        $this->shelf();

        foreach (['?limit=2&page=2' => 5, '?limit=2&page=9' => 5, '?q=aeroe' => 1, '?q=nothing' => 0] as $query => $total) {
            $page = $this->assertJsonResponse($this->authenticatedRequest('GET', '/api/books' . $query, $this->member), 200);
            self::assertSame($total, $page['meta']['total'], $query);
        }
    }

    public function testAuthorsAndSeriesAreGroupsOfBooks(): void
    {
        $this->shelf();
        $this->book($this->library, new BookFacts('En fjerde', ['GHITA NØRBY']));

        self::assertSame(
            [['Ghita Nørby', 4], ['Ove Sprogøe', 2]],
            array_map(static fn (array $group): array => [$group['name'], $group['bookCount']], $this->read('/api/books/authors', $this->member)),
        );
        self::assertSame(
            [['name' => 'Havnen', 'bookCount' => 3, 'coverUrl' => null, 'authors' => ['Ghita Nørby']]],
            $this->read('/api/books/series?q=havn', $this->member),
        );
        self::assertSame([], $this->read('/api/books/authors?q=wivel', $this->member));
        self::assertSame([], $this->read('/api/books/authors', $this->createTestUser()));
    }

    public function testLovedBooksAreMarkedAndCanBeListedAlone(): void
    {
        [$book] = $this->shelf();

        self::assertSame(['bookPublicId' => $book->getPublicId()->toString(), 'favorited' => true], $this->send('PUT', '/api/user/books/loved/' . $book->getPublicId(), $this->member, []));

        self::assertTrue($this->read($this->path($book), $this->member)['loved']);
        self::assertSame(['Havnefogeden'], array_column($this->read('/api/books?loved=true', $this->member), 'title'));
        self::assertSame([], $this->read('/api/books?loved=true', $this->createAdminUser()));
        self::assertFalse($this->send('DELETE', '/api/user/books/loved/' . $book->getPublicId(), $this->member, [])['favorited']);
        self::assertSame([], $this->read('/api/books?loved=true', $this->member));
        self::assertSame(404, $this->authenticatedRequest('PUT', '/api/user/books/loved/' . $this->book($this->library(), new BookFacts('Skjult'))->getPublicId(), $this->member)->getStatusCode());
    }

    public function testInvalidRequestsAreRefused(): void
    {
        foreach (['?sort=size', '?library=x', '?limit=101', '?loved=perhaps', '?q=' . str_repeat('a', 201)] as $query) {
            self::assertSame(400, $this->authenticatedRequest('GET', '/api/books' . $query, $this->member)->getStatusCode(), $query);
        }
        self::assertSame(404, $this->authenticatedRequest('GET', '/api/books/' . new PublicId(), $this->member)->getStatusCode());
        $this->client->request('GET', '/api/books');
        self::assertSame(401, $this->client->getResponse()->getStatusCode());
    }

    /** @return list<Book> as they were added */
    private function shelf(): array
    {
        $books = array_map(fn (BookFacts $facts): Book => $this->book($this->library, $facts), [
            new BookFacts('Havnefogeden', ['Ghita Nørby'], 'Havnen', '1'),
            new BookFacts('Fyrmesteren', ['Ghita Nørby'], 'Havnen', '2.5'),
            new BookFacts('Isvinter', ['Ghita Nørby'], 'Havnen', '10'),
            new BookFacts('Blæst', ['Ove Sprogøe']),
            new BookFacts('Ærø', ['Ove Sprogøe']),
        ]);
        foreach ($books as $day => $book) {
            $this->connection()->executeStatement('UPDATE books SET created_at = ? WHERE id = ?', ['2026-12-0' . ($day + 1) . ' 10:00:00+00', $book->getId()->toString()]);
        }

        return $books;
    }

    private function path(Book $book): string
    {
        return '/api/books/' . $book->getPublicId();
    }
}
