<?php

declare(strict_types=1);

namespace App\Tests\Functional\Books;

use App\Auth\Domain\Model\User;
use App\Books\Domain\Model\Book;
use App\Books\Domain\ValueObject\BookCondition;
use App\Books\Domain\ValueObject\BookFacts;
use App\Library\Domain\Model\Library;
use App\Shared\Domain\Model\PublicId;
use App\Tests\Functional\TestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/** What administrators change about books, over HTTP and on the console, which answer the same. */
final class BookCorrectionTest extends TestCase
{
    use BuildsBookLibrary;

    private const string TALE = 'Den første aften kom færgen sent. Fyret blinkede to gange, og så var der stille på øen. ';

    private User $administrator;
    private Library $library;

    protected function setUp(): void
    {
        parent::setUp();
        $this->administrator = $this->createAdminUser();
        $this->library = $this->library();
    }

    public function testOnlyAdministratorsCorrect(): void
    {
        $book = $this->book($this->library, new BookFacts('Fyrmesteren'));
        $member = $this->createTestUser();

        foreach ([['GET', ''], ['PATCH', ''], ['POST', '/join'], ['POST', '/separate']] as [$method, $path]) {
            self::assertSame(403, $this->authenticatedRequest($method, $this->path($book) . $path, $member, ['title' => 'x'])->getStatusCode(), $method . $path);
        }
        self::assertSame(403, $this->authenticatedRequest('GET', '/api/admin/books/review', $member)->getStatusCode());
    }

    public function testACorrectionChangesWhatIsGivenAndIsFoundByItsNewName(): void
    {
        $book = $this->book($this->library, new BookFacts('fyr_mester', ['G. Nørby'], 'Havnen', '2', 2019));

        $answer = $this->send('PATCH', $this->path($book), $this->administrator, ['title' => ' Fyrmesteren ', 'authors' => ['Ghita Nørby']]);

        self::assertSame(['Fyrmesteren', ['Ghita Nørby'], 'Havnen', '2', 2019, ['title', 'authors']], [$answer['title'], $answer['authors'], $answer['series'], $answer['seriesNumber'], $answer['year'], $answer['corrected']]);
        self::assertSame($answer, $this->read($this->path($book), $this->administrator));
        self::assertCount(1, $this->read('/api/books?q=fyrmesteren&author=Ghita%20N%C3%B8rby', $this->administrator));
        self::assertNull(json_decode($this->console('app:book:correct', ['book' => $book->getPublicId()->toString(), '--series' => '', '--json' => true]), true)['series']);
        self::assertStringContainsString('title, authors, series', $this->console('app:book:list', ['--book' => $book->getPublicId()->toString()]));

        foreach ([['title' => ''], ['title' => null], ['seriesNumber' => '3'], ['authors' => [7]], ['series' => str_repeat('ø', 501)]] as $body) {
            self::assertSame(422, $this->authenticatedRequest('PATCH', $this->path($book), $this->administrator, $body)->getStatusCode(), (string) json_encode($body));
        }
        self::assertSame(404, $this->authenticatedRequest('PATCH', '/api/admin/books/' . new PublicId(), $this->administrator, ['title' => 'x'])->getStatusCode());
        $this->console('app:book:correct', ['book' => $book->getPublicId()->toString()], exitCode: 2);
        $this->console('app:book:list', ['--book' => new PublicId()->toString()], exitCode: 1);
    }

    public function testAJoinMovesFilesPlacesMarksAndLoves(): void
    {
        $evenings = array_map(static fn (int $evening): string => "{$evening}. aften kom færgen sent.", range(1, 40));
        $text = [implode(' ', $evenings), str_repeat(self::TALE, 12)];
        $kept = $this->book($this->library, new BookFacts('Fyrmesteren'), $text);
        $joined = $this->book($this->library, new BookFacts('Fyrmesteren, rettet'), ['Forord.', ...$text]);
        foreach ([[$kept, 1, '2026-12-30T10:00:00Z'], [$joined, 2, '2026-12-30T11:00:00Z']] as [$book, $section, $time]) {
            $path = '/api/books/' . $book->getPublicId();
            $this->send('PUT', $path . '/position', $this->administrator, ['section' => $section, 'character' => $section * 100, 'end' => ['section' => $section, 'character' => 300], 'observedAt' => $time]);
            $this->send('PUT', "{$path}/bookmarks/{$section}/34", $this->administrator, ['note' => "Note {$section}"]);
        }
        $this->send('POST', '/api/books/' . $joined->getPublicId() . '/highlights', $this->administrator, ['section' => 2, 'start' => 34, 'end' => 39, 'color' => 'green'], 201);

        $this->send('PUT', '/api/user/books/loved/' . $joined->getPublicId(), $this->administrator, []);

        $answer = $this->send('POST', $this->path($kept) . '/join', $this->administrator, ['book' => $joined->getPublicId()->toString()]);

        self::assertSame(['Fyrmesteren', ['Fyrmesteren.epub', 'Fyrmesteren, rettet.epub']], [$answer['title'], array_column($answer['files'], 'path')]);
        self::assertSame(404, $this->authenticatedRequest('GET', $this->path($joined), $this->administrator)->getStatusCode());
        $book = $this->read('/api/books/' . $kept->getPublicId(), $this->administrator);
        self::assertTrue($book['loved']);
        self::assertSame(['section' => 1, 'character' => 200], $book['reading']['place'], 'The later place, in the count of the file that is read.');
        $marks = $this->read('/api/books/' . $kept->getPublicId() . '/marks', $this->administrator);
        self::assertSame([['bookmark', 1, 34, 'Note 1'], ['bookmark', 1, 34, 'Note 2'], ['highlight', 1, 34, null]], array_map(static fn (array $mark): array => [$mark['kind'], $mark['section'], $mark['start'], $mark['note']], $marks));
    }

    public function testBookmarksAtOnePlaceOfTwoFilesWithOneCountBecomeOne(): void
    {
        [$one, $two] = [$this->book($this->library, new BookFacts('Bind 1'), ['Kort tekst.']), $this->book($this->library, new BookFacts('Bind 2'), ['Kort tekst.'])];
        foreach ([[$one, 'Første'], [$two, 'Anden']] as [$book, $note]) {
            $this->send('PUT', '/api/books/' . $book->getPublicId() . '/bookmarks/1/5', $this->administrator, ['note' => $note]);
        }

        $this->console('app:book:join', ['book' => $one->getPublicId()->toString(), 'joined' => $two->getPublicId()->toString(), '--force' => true]);

        self::assertSame(["Første\n\nAnden"], array_column($this->read('/api/books/' . $one->getPublicId() . '/marks', $this->administrator), 'note'));
    }

    public function testAJoinThatMakesNoSenseIsRefused(): void
    {
        $book = $this->book($this->library, new BookFacts('Fyrmesteren'));
        $other = $this->book($this->library(), new BookFacts('Andet bibliotek'));

        foreach ([[$book->getPublicId(), 422], [$other->getPublicId(), 422], [new PublicId(), 404], ['x', 422]] as [$id, $status]) {
            self::assertSame($status, $this->authenticatedRequest('POST', $this->path($book) . '/join', $this->administrator, ['book' => (string) $id])->getStatusCode());
        }
        $this->console('app:book:join', ['book' => $book->getPublicId()->toString(), 'joined' => $other->getPublicId()->toString()], exitCode: 2);
        self::assertSame(2, $this->connection()->fetchOne('SELECT count(*) FROM books'));
    }

    public function testASeparatedFileIsABookOfItsOwnAndTheMarksStay(): void
    {
        $book = $this->book($this->library, new BookFacts('Fyrmesteren'));
        $file = $this->bookFile($book, 'Skoleudgave.epub', ['Fyret blinkede to gange.'])->getPublicId()->toString();
        $this->send('PUT', '/api/books/' . $book->getPublicId() . '/bookmarks/1/5', $this->administrator, ['note' => 'Bliver']);

        $answer = $this->send('POST', $this->path($book) . '/separate', $this->administrator, ['file' => $file]);

        self::assertNotSame($book->getPublicId()->toString(), $answer['publicId']);
        self::assertSame([$file], array_column($answer['files'], 'publicId'));
        self::assertCount(1, $this->read('/api/books/' . $book->getPublicId() . '/marks', $this->administrator));
        $last = $this->assertJsonResponse($this->authenticatedRequest('POST', $this->path($book) . '/separate', $this->administrator, ['file' => $this->read($this->path($book), $this->administrator)['files'][0]['publicId']]), 409);
        self::assertSame('last_file', $last['error']['details']['reason']);
        $this->bookFile($book, 'Slettet.epub', ['Fyret blinkede to gange.'], available: false);
        self::assertSame(409, $this->authenticatedRequest('POST', $this->path($book) . '/separate', $this->administrator, ['file' => $this->read($this->path($book), $this->administrator)['files'][0]['publicId']])->getStatusCode(), 'A deleted file does not keep the book.');
        $this->console('app:book:separate', ['book' => $book->getPublicId()->toString(), 'file' => $file], exitCode: 1);
    }

    public function testWhatNeedsALookIsListedUntilItIsDecided(): void
    {
        $sections = [str_repeat(self::TALE, 20)];
        $this->book($this->library, new BookFacts('Alt i orden', ['Ove Sprogøe']));
        $nameless = $this->book($this->library, new BookFacts('Uden navn'));
        $locked = Book::create($this->library->getId(), new BookFacts('Den lukkede bog'));
        $this->bookRepository()->add($locked);
        $this->bookFile($locked, 'locked.epub', [], condition: BookCondition::Protected);
        $gone = Book::create($this->library->getId(), new BookFacts('Tabt'));
        $this->bookRepository()->add($gone);
        $this->bookFile($gone, 'gone.epub', [], condition: BookCondition::Damaged, available: false);
        $editions = [];
        foreach (['Fyrmesteren', 'FYRMESTEREN', 'En anden bog'] as $index => $title) {
            $editions[] = $book = Book::create($this->library->getId(), new BookFacts($title, ['Ghita Nørby']));
            $this->bookRepository()->add($book);
            $this->bookFile($book, "edition {$index}.epub", [...$sections, "Udgave {$index}"], identifier: 'urn:isbn:9788700000001');
        }
        $elsewhere = Book::create($this->library()->getId(), new BookFacts('Fyrmesteren', ['Ghita Nørby']));
        $this->bookRepository()->add($elsewhere);
        $this->bookFile($elsewhere, 'edition.epub', $sections, identifier: 'urn:isbn:9788700000001');

        $reviews = $this->read('/api/admin/books/review', $this->administrator);

        self::assertSame([
            ['protected', 'Den lukkede bog', 'locked.epub', null],
            ['same_edition', 'FYRMESTEREN', 'edition 1.epub', 'Fyrmesteren'],
            ['no_author', 'Uden navn', 'Uden navn.epub', null],
        ], array_map(static fn (array $review): array => [$review['reason'], $review['book']['title'], $review['file']['path'], $review['other']['title'] ?? null], $reviews));
        self::assertSame($reviews, json_decode($this->console('app:book:review', ['--json' => true]), true));

        $this->send('PATCH', $this->path($nameless), $this->administrator, ['authors' => []]);
        $this->send('PATCH', $this->path($editions[0]), $this->administrator, ['title' => 'Fyrmesteren']);
        self::assertSame(['protected'], array_column($this->read('/api/admin/books/review', $this->administrator), 'reason'));
    }

    public function testTheConsoleListsWhatTheApiLists(): void
    {
        $this->book($this->library, new BookFacts('Fyrmesteren', ['Ghita Nørby'], 'Havnen', '2'));
        $this->book($this->library, new BookFacts('Havnefogeden'));

        self::assertSame($this->read('/api/books', $this->administrator), json_decode($this->console('app:book:list', ['--json' => true]), true));
        $table = $this->console('app:book:list', ['--query' => 'noerby']);
        self::assertStringContainsString('Havnen, 2', $table);
        self::assertStringNotContainsString('Havnefogeden', $table);
        $this->console('app:book:list', ['--limit' => '101'], exitCode: 2);
    }

    /** @param array<string, string|bool> $input */
    private function console(string $command, array $input, int $exitCode = 0): string
    {
        $tester = new CommandTester(new Application(static::$kernel)->find($command));
        self::assertSame($exitCode, $tester->execute($input, ['interactive' => false, 'capture_stderr_separately' => true]), $tester->getDisplay() . $tester->getErrorOutput());

        return $tester->getDisplay();
    }

    private function path(Book $book): string
    {
        return '/api/admin/books/' . $book->getPublicId();
    }
}
