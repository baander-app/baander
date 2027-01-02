<?php

declare(strict_types=1);

namespace App\Tests\Functional\Books;

use App\Auth\Domain\Model\User;
use App\Books\Domain\Model\Book;
use App\Books\Domain\ValueObject\BookFacts;
use App\Books\Domain\ValueObject\Chapter;
use App\Books\Domain\ValueObject\Place;
use App\Books\Domain\ValueObject\SectionText;
use App\Library\Application\Port\LibraryAccessPortInterface;
use App\Library\Domain\Model\Library;
use App\Shared\Application\Http\BaanderHeader;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\Service\MarkText;
use App\Tests\Functional\TestCase;
use Symfony\Component\HttpFoundation\Response;

final class BookMarkTest extends TestCase
{
    use BuildsBookLibrary;

    private const string FIRST = 'Den første aften kom færgen sent, og ingen stod på kajen.';
    private const string SECOND = 'Fyret blinkede to gange.Så var der stille på øen, til vinden kom fra vest.';

    private User $member;
    private Library $library;
    private Book $book;

    protected function setUp(): void
    {
        parent::setUp();
        $this->member = $this->createTestUser();
        $this->library = $this->library(null, $this->member);
        $this->book = Book::create($this->library->getId(), new BookFacts('Fyrmesteren', ['Ghita Nørby']));
        $this->bookRepository()->add($this->book);
        $this->bookFile($this->book, 'fyr.epub', [self::FIRST, new SectionText(self::SECOND, [0, 24])], [new Chapter('Anden aften', 0, new Place(2, 0))]);
    }

    public function testABookmarkStandsBeforeACharacterForItsMemberAlone(): void
    {
        $mark = $this->bookmark(2, 6);

        self::assertSame(['publicId', 'kind', 'section', 'start', 'end', 'text', 'color', 'words', 'note', 'chapter', 'progress', 'createdAt', 'updatedAt'], array_keys($mark));
        $words = 'blinkede to gange. Så var der stille på øen, til vinden kom fra vest.';
        self::assertSame(['bookmark', 2, 6, null, null, null, $words, null, 'Anden aften'], array_slice($mark, 1, 9) |> array_values(...));
        self::assertSame(floor(10_000 * (mb_strlen(self::FIRST) + 6) / mb_strlen(self::FIRST . self::SECOND)) / 10_000, $mark['progress']);
        self::assertSame([$mark], $this->marks());
        $administrator = $this->createAdminUser();
        self::assertSame([], $this->read($this->path() . '/marks', $administrator));
        self::assertSame([], $this->read('/api/user/book-marks', $administrator));
        self::assertSame(404, $this->authenticatedRequest('PUT', '/api/books/marks/' . $mark['publicId'], $administrator, ['note' => 'Hej'])->getStatusCode());
    }

    public function testARepeatedBookmarkChangesNothingAndItsNoteIsReplacedKeptAndRemoved(): void
    {
        $this->bookmark(2, 6, ['note' => 'Opskrift']);
        $this->connection()->executeStatement("UPDATE book_marks SET created_at = '2026-12-01 10:00:00+00', updated_at = '2026-12-01 10:00:00+00'");
        $stored = $this->marks();

        self::assertSame($stored, [$this->bookmark(2, 6, ['note' => 'Opskrift'])]);
        self::assertSame($stored, [$this->bookmark(2, 6)], 'A device that has not seen the note does not erase it.');
        $changed = $this->bookmark(2, 6, ['note' => " Til\0 Ghita\r\nog Ove \n"]);
        self::assertSame(["Til Ghita\nog Ove", '2026-12-01T10:00:00+00:00', $stored[0]['publicId']], [$changed['note'], $changed['createdAt'], $changed['publicId']]);
        self::assertGreaterThan($changed['createdAt'], $changed['updatedAt']);
        self::assertNull($this->bookmark(2, 6, ['note' => null])['note']);
        self::assertCount(1, $this->marks());
    }

    public function testAHighlightTakesItsWordsFromTheBook(): void
    {
        $mark = $this->highlight(2, 6, 35, ['note' => 'Smukt']);

        self::assertSame(['highlight', 2, 6, 35, "blinkede to gange.\nSå var der", 'yellow', null, 'Smukt'], array_slice($mark, 1, 8) |> array_values(...));
        self::assertNotSame($mark['publicId'], $this->highlight(2, 6, 35)['publicId'], 'Each request adds one.');

        $changed = $this->send('PUT', '/api/books/marks/' . $mark['publicId'], $this->member, ['color' => 'pink']);
        self::assertSame(['pink', 'Smukt'], [$changed['color'], $changed['note']]);
        $changed = $this->send('PUT', '/api/books/marks/' . $mark['publicId'], $this->member, ['note' => '']);
        self::assertSame(['pink', null], [$changed['color'], $changed['note']]);
    }

    public function testMarksAreListedInTheOrderOfTheBookAndRemoved(): void
    {
        $third = $this->bookmark(2, 40);
        $first = $this->bookmark(1, 50);
        $second = $this->highlight(2, 0, 5);
        self::assertSame([$first, $second, $third], $this->marks());

        foreach ([$second['publicId'], $second['publicId'], new PublicId()->toString()] as $id) {
            self::assertSame(204, $this->authenticatedRequest('DELETE', '/api/books/marks/' . $id, $this->member)->getStatusCode());
        }
        self::assertSame([$first, $third], $this->marks());
    }

    public function testWhatTheBookDoesNotHoldIsRefused(): void
    {
        self::assertSame('The book has no character 500 in section 1.', $this->assertJsonResponse($this->put(1, 500), 422)['error']['message']);
        self::assertSame(422, $this->put(3, 0)->getStatusCode());
        self::assertSame(422, $this->put(1, 0, ['note' => str_repeat('å', MarkText::MAX_NOTE_LENGTH + 1)])->getStatusCode());
        foreach ([[1, 5, 500, 'yellow'], [1, 5, 5, 'yellow'], [3, 0, 1, 'yellow'], [1, 0, 5, 'red'], [1, 0, MarkText::MAX_PASSAGE_LENGTH + 1, 'yellow'], [1, 10, 11, 'yellow']] as [$section, $start, $end, $color]) {
            $body = ['section' => $section, 'start' => $start, 'end' => $end, 'color' => $color];
            self::assertSame(422, $this->authenticatedRequest('POST', $this->path() . '/highlights', $this->member, $body)->getStatusCode(), (string) json_encode($body));
        }
        $bookmark = $this->bookmark(1, 0);
        self::assertSame('Only a highlight has a color.', $this->assertJsonResponse(
            $this->authenticatedRequest('PUT', '/api/books/marks/' . $bookmark['publicId'], $this->member, ['color' => 'blue']),
            422,
        )['error']['message']);
        self::assertSame([$bookmark], $this->marks());
    }

    public function testAMarkInAFormerTextIsRefusedWhenTheClientSaysWhichItCountedIn(): void
    {
        $revision = $this->read($this->path(), $this->member)['revision'];
        self::assertSame(200, $this->put(1, 0, ['revision' => $revision])->getStatusCode());

        foreach ([$this->put(1, 4, ['revision' => '0123456789abcdef']), $this->authenticatedRequest('POST', $this->path() . '/highlights', $this->member, ['section' => 1, 'start' => 0, 'end' => 3, 'color' => 'blue', 'revision' => '0123456789abcdef'])] as $answer) {
            self::assertSame([409, 'book_changed'], [$answer->getStatusCode(), json_decode((string) $answer->getContent(), true)['error']['details']['reason']]);
        }
        self::assertCount(1, $this->marks());
    }

    public function testABookHoldsAsManyMarksAsItCan(): void
    {
        $this->bookmark(1, 0);
        $this->connection()->executeStatement(<<<'SQL'
            INSERT INTO book_marks (id, public_id, user_id, book_id, numbering, section, char_index, text_before, text_after, created_at, updated_at)
            SELECT gen_random_uuid(), lpad(CAST(number AS text), 21, '0'), user_id, book_id, 'other', 1, number, '', '', created_at, updated_at
            FROM book_marks, generate_series(1000, 999 + CAST(:more AS integer)) AS number
            SQL, ['more' => MarkText::MAX_MARKS - 1]);

        $refusal = $this->assertJsonResponse($this->put(1, 1), 409);
        self::assertSame('too_many_marks', $refusal['error']['details']['reason']);
        self::assertSame(409, $this->authenticatedRequest('POST', $this->path() . '/highlights', $this->member, ['section' => 1, 'start' => 0, 'end' => 3, 'color' => 'blue'])->getStatusCode());
        self::assertSame('Fuld', $this->bookmark(1, 0, ['note' => 'Fuld'])['note'], 'A bookmark that is there still takes a note.');
    }

    public function testMarksStandAtTheirWordsWhenTheTextChangedAndABookmarkIsSetOnce(): void
    {
        $bookmark = $this->bookmark(2, 49, ['note' => 'Vinden']);
        $highlight = $this->highlight(2, 24, 45);

        foreach ($this->bookRepository()->findFilesOfBook($this->book->getId()) as $file) {
            $this->bookRepository()->removeFile($file);
        }
        $this->bookFile($this->book, 'fyr 2.epub', ['Et nyt forord.', self::FIRST, new SectionText('Uden for bogen. ' . str_replace('var der stille', 'var der helt stille', self::SECOND), [0, 16, 40])]);

        [$movedHighlight, $movedBookmark] = $this->marks();
        self::assertSame([$highlight['publicId'], 3, 40, 66, 'Så var der helt stille på'], [$movedHighlight['publicId'], $movedHighlight['section'], $movedHighlight['start'], $movedHighlight['end'], $movedHighlight['text']]);
        self::assertSame([$bookmark['publicId'], 3, 70], [$movedBookmark['publicId'], $movedBookmark['section'], $movedBookmark['start']]);
        self::assertSame([$bookmark['publicId'], 'Vinden'], [$this->bookmark(3, 70)['publicId'], $this->marks()[1]['note']]);
        self::assertCount(2, $this->marks());
    }

    public function testAllMarksAreListedTheLastChangedFirstAndFoundByTheirWords(): void
    {
        $other = $this->book($this->library, new BookFacts('Havnefogeden'), [self::FIRST, self::SECOND]);
        $this->bookmark(1, 0, ['note' => 'Læs igen']);
        $this->highlight(2, 0, 23);
        $this->connection()->executeStatement("UPDATE book_marks SET updated_at = CASE WHEN color IS NULL THEN timestamptz '2026-12-02 10:00:00+00' ELSE timestamptz '2026-12-01 10:00:00+00' END");
        $book = $this->book;
        $this->book = $other;
        $this->highlight(2, 24, 41, ['note' => 'igen og igen']);

        $all = $this->read('/api/user/book-marks', $this->member);
        $books = array_column($all, 'book');
        self::assertSame(['Havnefogeden', 'Fyrmesteren', 'Fyrmesteren'], array_column($books, 'title'));
        self::assertSame(['highlight', 'bookmark', 'highlight'], array_column($all, 'kind'));
        self::assertSame([$all[2]['publicId']], array_column($this->read('/api/user/book-marks?q=GANGE%20fyret', $this->member), 'publicId'));
        self::assertSame([$all[0]['publicId'], $all[1]['publicId']], array_column($this->read('/api/user/book-marks?q=igen', $this->member), 'publicId'));
        self::assertSame([$all[1]['publicId']], array_column($this->read('/api/user/book-marks?q=%22l%C3%A6s%20igen%22', $this->member), 'publicId'));

        $this->removeFilesOf($book);
        self::assertCount(1, $this->read('/api/user/book-marks', $this->member));
        static::getContainer()->get(LibraryAccessPortInterface::class)->revoke(Uuid::fromString($this->member->getId()->toString()), $this->library->getId());
        self::assertSame([], $this->read('/api/user/book-marks', $this->member));
        self::assertSame(404, $this->authenticatedRequest('DELETE', '/api/books/marks/' . $all[0]['publicId'], $this->member)->getStatusCode());
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function bookmark(int $section, int $character, array $body = []): array
    {
        return $this->assertJsonResponse($this->put($section, $character, $body), 200, 'data')['data'];
    }

    /** @param array<string, mixed> $body */
    private function put(int $section, int $character, array $body = []): Response
    {
        // Not authenticatedRequest(), which leaves an empty body out.
        $this->client->request('PUT', $this->path() . "/bookmarks/{$section}/{$character}", server: [
            'CONTENT_TYPE' => 'application/json',
            BaanderHeader::TestUserId->serverKey() => $this->member->getId()->toString(),
        ], content: (string) json_encode((object) $body));

        return $this->client->getResponse();
    }

    /**
     * @param array<string, mixed> $more
     *
     * @return array<string, mixed>
     */
    private function highlight(int $section, int $start, int $end, array $more = []): array
    {
        return $this->send('POST', $this->path() . '/highlights', $this->member, ['section' => $section, 'start' => $start, 'end' => $end, 'color' => 'yellow', ...$more], 201);
    }

    /** @return list<array<string, mixed>> */
    private function marks(): array
    {
        return $this->read($this->path() . '/marks', $this->member);
    }

    private function path(): string
    {
        return '/api/books/' . $this->book->getPublicId();
    }
}
