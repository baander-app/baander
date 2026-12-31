<?php

declare(strict_types=1);

namespace App\Tests\Functional\Books;

use App\Auth\Domain\Model\User;
use App\Books\Application\Exception\WordsTooCommonException;
use App\Books\Domain\ValueObject\BookFacts;
use App\Books\Domain\ValueObject\Chapter;
use App\Books\Domain\ValueObject\Place;
use App\Books\Infrastructure\Doctrine\Query\PassageSearchQuery;
use App\Library\Domain\Model\Library;
use App\Shared\Domain\Model\SearchOptions;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Shared\Domain\ValueObject\SearchedWords;
use App\Shared\Infrastructure\Doctrine\WordIndex;
use App\Tests\Functional\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class BookSearchTest extends TestCase
{
    use BuildsBookLibrary;

    private const string FILLER = 'Der skete ikke noget den dag, og ingen kom forbi. ';

    private User $member;
    private Library $library;

    protected function setUp(): void
    {
        parent::setUp();
        $this->member = $this->createTestUser();
        $this->library = $this->library(null, $this->member);
    }

    /** Other scans have no scores, and what the planner takes depends on the size of the library. */
    public function testTheIndexIsReadByIndexScansAlone(): void
    {
        self::assertSame([['off', 'off']], array_map(array_values(...), WordIndex::rows(
            $this->connection(),
            "SELECT current_setting('enable_seqscan'), current_setting('enable_bitmapscan') AS bitmap",
            [],
        )));
    }

    public function testWordsAreFoundInsideOfBooksWithTheirPlacesLineAndChapter(): void
    {
        $this->book($this->library, new BookFacts('Uden ord'), [self::FILLER]);
        $this->book($this->library(), new BookFacts('Skjult'), ['Kaptajnen kom om bord.']);
        $last = str_repeat(self::FILLER, 5) . "Kap\u{AD}tajnen gik i land på Ærø.";
        $this->book($this->library, new BookFacts('Den lange rejse'), [str_repeat(self::FILLER, 60) . 'Kaptajnen sov.', $last], [new Chapter('Første del', 0, new Place(1, 0)), new Chapter('Ærø', 1, new Place(2, 0))]);
        $this->book($this->library, new BookFacts('Den korte rejse'), ['Kaptajnen sejlede.']);

        $answer = $this->search('/api/books/search?q=kaptajnen');

        $books = array_column($answer['data'], 'book');
        self::assertSame(['Den lange rejse', 'Den korte rejse'], array_column($books, 'title'));
        self::assertSame([2, 1], array_column($answer['data'], 'passageCount'));
        self::assertSame(2, $answer['meta']['total']);
        $find = $answer['data'][0]['finds'][1];
        $start = mb_strpos($last, 'Kap');
        self::assertSame([2, [[$start, $start + 10]], 'Ærø'], [$find['section'], $find['words'], $find['chapter']]);
        $matches = array_filter($find['line'], static fn (array $piece): bool => $piece['match']);
        $pieces = array_column($find['line'], 'text');
        self::assertSame(['Kaptajnen'], array_column($matches, 'text'));
        self::assertStringEndsWith('Kaptajnen gik i land på Ærø.', implode('', $pieces));
        self::assertSame($answer['data'][0]['finds'], $this->search('/api/books/' . $answer['data'][0]['book']['publicId'] . '/search?q=kaptajnen')['data']);
    }

    public function testEachFindInABookIsListedOnceInItsOrder(): void
    {
        $text = '';
        $places = [];
        for ($number = 0; $number < 120; ++$number) {
            $text .= str_repeat(self::FILLER, 1 + $number % 4);
            $places[] = mb_strlen($text);
            $text .= 'Fyret blinkede. ' . self::FILLER;
        }
        $book = $this->book($this->library, new BookFacts('Fyrmesteren'), [$text]);
        $path = '/api/books/' . $book->getPublicId() . '/search?q=fyret';

        $found = [];
        for ($page = 1; $page <= 3; ++$page) {
            $answer = $this->search("{$path}&limit=50&page={$page}");
            self::assertSame(120, $answer['meta']['total']);
            array_push($found, ...$answer['data']);
        }

        self::assertSame(array_map(static fn (int $place): array => [[$place, $place + 5]], $places), array_column($found, 'words'));
    }

    public function testSeveralWordsAndPhrases(): void
    {
        $this->book($this->library, new BookFacts('Rødgrød'), ['Rødgrød med fløde, sagde Ghita. ' . str_repeat(self::FILLER, 60) . 'Flødeis.']);
        $this->book($this->library, new BookFacts('Fløde'), ['Fløden var sur. ' . str_repeat(self::FILLER, 60) . 'Der var ingen rødgrød.']);

        self::assertSame(['Rødgrød'], $this->titles('fløde rødgrød'), 'The words have to stand in one passage.');
        self::assertSame(['Rødgrød'], $this->titles('"roedgroed med floede"'));
        self::assertSame([], $this->titles('"med rødgrød"'));
        self::assertEqualsCanonicalizing(['Rødgrød', 'Fløde'], $this->titles('floede'));
        self::assertSame([], $this->titles('"flød"'));
        foreach (['', '?!', '%22'] as $nothing) {
            self::assertSame([], $this->titles($nothing));
        }
    }

    /** @param list<string> $queries */
    #[DataProvider('languages')]
    public function testBooksInAnyScriptAreFoundTogetherAndAlone(string $text, array $queries): void
    {
        $this->book($this->library, new BookFacts('Fyld'), [self::FILLER]);
        $book = $this->book($this->library, new BookFacts('Bogen'), [$text]);

        foreach ($queries as $query) {
            $together = $this->search('/api/books/search?q=' . rawurlencode($query))['data'];
            $books = array_column($together, 'book');
            self::assertSame(['Bogen'], array_column($books, 'title'), $query);
            self::assertNotSame([], $together[0]['finds'], $query);
            self::assertSame($together[0]['finds'], $this->search('/api/books/' . $book->getPublicId() . '/search?q=' . rawurlencode($query))['data'], $query);
        }
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function languages(): iterable
    {
        yield 'accents' => ['Han sad på en café i Århus om sommeren, l’été.', ['cafe', 'Café', 'ete', 'aarhus', '"en cafe"']];
        yield 'Japanese' => ['昨日の夜は東京駅で友達に会いました。', ['東京', '東京駅', '友達', '"友達"']];
        yield 'Chinese' => ['我昨天在北京大学看见了他。', ['北京', '大学', '北京大学']];
        yield 'Thai' => ['เมื่อคืนคุณดื่มน้ำที่ไหน ฉันจะกลับบ้าน', ['บ้าน', 'คุณ', 'ฉัน', 'น้ำ']];
        yield 'Lao' => ['ຂ້ອຍກັບບ້ານ', ['ບ້ານ']];
        yield 'Khmer' => ['ខ្ញុំទៅផ្ទះហើយ', ['ផ្ទះ']];
        yield 'Burmese' => ['ကျွန်တော်အိမ်ပြန်မယ်', ['အိမ်']];
        yield 'Korean' => ['어제 서울에서 친구를 만났다.', ['서울', '친구', '만났다']];
    }

    public function testWordsThatStandInTooManyPassagesAreRefusedWithAReason(): void
    {
        $this->book($this->library, new BookFacts('Fyrmesteren'), [str_repeat(self::FILLER, 200) . 'Fyret slukkede.']);
        $search = new PassageSearchQuery($this->connection(), most: 3);

        self::assertSame(1, $search->books(SearchedWords::in('fyret'), SearchOptions::create('fyret'), LibraryReadScope::unrestricted())['total']);
        $this->expectException(WordsTooCommonException::class);
        $search->books(SearchedWords::in('ikke'), SearchOptions::create('ikke'), LibraryReadScope::none());
    }

    public function testABookAnswersFromTheFileThatIsRead(): void
    {
        $book = $this->book($this->library, new BookFacts('Fyrmesteren'), ['Fyret blinkede.']);
        $this->bookFile($book, 'second.epub', ['Ét fyr. Fyret slukkede.']);

        self::assertSame(['Fyrmesteren'], $this->titles('blinkede'));
        self::assertSame([], $this->titles('slukkede'));
        $this->connection()->executeStatement("UPDATE library_file_index SET available = FALSE WHERE path LIKE '%/Fyrmesteren.epub'");
        self::assertSame(['Fyrmesteren'], $this->titles('slukkede'));
        self::assertSame([], $this->titles('blinkede'));
    }

    public function testALongQueryIsRefused(): void
    {
        self::assertSame(400, $this->authenticatedRequest('GET', '/api/books/search?q=' . str_repeat('a', 201), $this->member)->getStatusCode());
        self::assertSame(400, $this->authenticatedRequest('GET', '/api/books/search?q=fyr&limit=51', $this->member)->getStatusCode());
    }

    /** @return list<string> of the books that hold the words */
    private function titles(string $query): array
    {
        return array_column(array_column($this->search('/api/books/search?q=' . rawurlencode(rawurldecode($query)))['data'], 'book'), 'title');
    }

    /** @return array{data: list<array<string, mixed>>, meta: array{total: int, ...}} */
    private function search(string $path): array
    {
        return $this->assertJsonResponse($this->authenticatedRequest('GET', $path, $this->member), 200, 'data');
    }
}
