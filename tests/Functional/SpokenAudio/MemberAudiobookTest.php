<?php

declare(strict_types=1);

namespace App\Tests\Functional\SpokenAudio;

use App\Auth\Domain\Model\User;
use App\Library\Domain\Model\Library;
use App\Shared\Domain\Model\SearchOptions;
use App\SpokenAudio\Application\Port\AudiobookCatalogReadInterface;
use App\SpokenAudio\Domain\Model\Audiobook;
use App\SpokenAudio\Domain\ValueObject\AudioCondition;
use App\SpokenAudio\Domain\ValueObject\BookFacts;
use App\SpokenAudio\Domain\ValueObject\Chapter;
use App\Tests\Functional\TestCase;
use PHPUnit\Framework\Attributes\TestWith;

final class MemberAudiobookTest extends TestCase
{
    use BuildsAudiobookLibrary;

    private User $member;
    private Library $library;

    protected function setUp(): void
    {
        parent::setUp();
        $this->member = $this->createTestUser();
        $this->library = $this->library($this->member);
    }

    public function testAMemberSeesTheBooksOfOpenLibrariesWhoseFilesAreThere(): void
    {
        $this->named('Winter Letters');
        $this->named('Salt Road');
        $this->book($this->library, new BookFacts(title: 'Gone'), ['Gone/01.mp3'], available: false);
        $foreign = $this->book($this->library(), new BookFacts(title: 'Foreign', authors: ['Ove Sprogøe'], series: 'Tides'), ['Foreign/01.mp3']);

        $response = $this->authenticatedRequest('GET', '/api/audiobooks', $this->member);
        $page = $this->assertJsonResponse($response, 200, 'data');

        self::assertSame(['Salt Road', 'Winter Letters'], array_column($page['data'], 'title'));
        self::assertSame(2, $page['meta']['total'] ?? $page['total'] ?? null);
        self::assertStringNotContainsString('.mp3', (string) $response->getContent());
        self::assertSame(['Salt Road'], $this->titles('limit=1'));
        self::assertSame(['Winter Letters'], $this->titles('limit=1&page=2'));
        self::assertSame([], $this->names('authors'));
        self::assertSame([], $this->names('series'));
        self::assertSame(404, $this->statusOf('/api/audiobooks/' . $foreign->getPublicId()->toString()));
        self::assertSame(401, $this->anonymousRequest('GET', '/api/audiobooks')->getStatusCode());
    }

    public function testABookOfWhichNoFileCanBePlayedIsLeftToAdministrators(): void
    {
        $facts = new BookFacts(title: 'Salt Road', authors: ['Bodil Kjer'], series: 'Tides');
        $damaged = $this->book($this->library, $facts, []);
        $this->file($damaged, $this->library, 'Salt Road.mp3', null, AudioCondition::Damaged);

        self::assertSame([[], [], []], [$this->titles(''), $this->names('authors'), $this->names('series')]);
        self::assertSame(404, $this->statusOf('/api/audiobooks/' . $damaged->getPublicId()->toString()));
        self::assertSame(['Salt Road'], array_column(static::getContainer()->get(AudiobookCatalogReadInterface::class)->books(SearchOptions::create('', 50, 0))->getItems(), 'facts') |> (static fn (array $facts): array => array_column($facts, 'title')));
    }

    /** @param list<string> $titles */
    #[TestWith(['salt', ['Salt Road']])]
    #[TestWith(['road kjer', ['Salt Road']])]
    #[TestWith(['bo kjer', ['Salt Road']])]
    #[TestWith(['b.o. kjer', ['Salt Road']])]
    #[TestWith(['Søren', ['Winter Letters']])]
    #[TestWith(['soeren', ['Winter Letters']])]
    #[TestWith(['passer', ['Salt Road', 'Winter Letters']])]
    #[TestWith(['tides', ['Salt Road']])]
    #[TestWith(['100%', []])]
    #[TestWith(['salt letters', []])]
    public function testBooksAreFoundByTitleAuthorNarratorAndSeries(string $words, array $titles): void
    {
        $this->named('Salt Road', ['B. O. Kjer'], 'Tides', narrators: ['Dirch Passer']);
        $this->named('Winter Letters', ['Søren Holm'], narrators: ['Dirch Passer']);

        self::assertSame($titles, $this->titles('q=' . rawurlencode($words)));
    }

    public function testOrders(): void
    {
        $this->named('The Tide', ['Bodil Kjer'], 'Tides', '10');
        $this->named('Salt Road', ['Bodil Kjer'], 'Tides', '2');
        $this->named('Winter Letters', ['Bodil Kjer'], 'Tides', '3');
        $this->named('Between', ['Bodil Kjer'], 'Tides', '2.5');
        $this->named('Afterword', ['Bodil Kjer'], 'Tides');
        $this->named('A Lone Book', ['Bodil Kjer']);
        $this->named('Zebra', ['Astrid Villaume']);
        $ofTides = ['Salt Road', 'Between', 'Winter Letters', 'The Tide', 'Afterword'];

        self::assertSame($ofTides, $this->titles('series=TIDES'));
        self::assertSame(['Afterword', 'Between', 'Salt Road', 'The Tide', 'Winter Letters'], $this->titles('series=Tides&sort=title_asc'));
        self::assertSame(['Zebra', 'Winter Letters'], array_slice($this->titles('sort=title_desc'), 0, 2));
        self::assertSame(['Zebra', ...$ofTides, 'A Lone Book'], $this->titles('sort=author_asc'));
        self::assertSame(['Zebra', 'A Lone Book', 'Afterword'], array_slice($this->titles('sort=added_desc'), 0, 3));
    }

    public function testSpellingsOfOneAuthorAreOnePerson(): void
    {
        $this->named('Salt Road', ['B. O. Kjer', 'Ove Sprogøe'], 'Tides', '1');
        $this->named('Winter Letters', ['B.O. Kjer'], 'Tides', '0.5');
        $this->named('The Stone Pier', ['B. O. Kjer'], 'TIDES', '2');
        $second = $this->library($this->member);
        $this->book($second, new BookFacts(title: 'Elsewhere', authors: ['BO Kjer']), ['Elsewhere.mp3']);

        self::assertSame(
            [
                ['name' => 'B. O. Kjer', 'bookCount' => 4, 'coverUrl' => null, 'authors' => []],
                ['name' => 'Ove Sprogøe', 'bookCount' => 1, 'coverUrl' => null, 'authors' => []],
            ],
            $this->read('/api/audiobooks/authors'),
        );
        self::assertSame(['Elsewhere', 'Salt Road', 'The Stone Pier', 'Winter Letters'], $this->titles('author=' . rawurlencode('b.o. kjer')));
        self::assertSame([['B. O. Kjer', 3], ['Ove Sprogøe', 1]], array_map(
            static fn (array $author): array => [$author['name'], $author['bookCount']],
            $this->read('/api/audiobooks/authors?library=' . $this->library->getPublicId()->toString()),
        ));
        self::assertSame(['Elsewhere'], $this->titles('library=' . $second->getPublicId()->toString()));
        self::assertSame(['Ove Sprogøe'], $this->names('authors?q=sprog'));
        self::assertSame(
            [['name' => 'Tides', 'bookCount' => 3, 'coverUrl' => null, 'authors' => ['B.O. Kjer']]],
            $this->read('/api/audiobooks/series?q=tid'),
        );
    }

    public function testABookWithItsChaptersAndTheFilesThatPlay(): void
    {
        $book = $this->book($this->library, new BookFacts(title: 'Salt Road', publisher: 'Pier Press', description: 'A road of salt.'), ['Salt Road/01.mp3', 'Salt Road/02.mp3', 'Salt Road/03.mp3']);
        $this->file($book, $this->library, 'Salt Road/04.mp3', null, AudioCondition::Damaged);
        $files = $this->filesOf($book);
        $this->audiobooks()->replaceChapters($files[3], [new Chapter('Arrival', 0, 20_000), new Chapter('Winter', 20_000, Chapter::OPEN_END)]);
        $path = '/api/audiobooks/' . $book->getPublicId()->toString();

        $detail = $this->read($path);
        self::assertSame(['Pier Press', 'A road of salt.', 180_000, true], [$detail['publisher'], $detail['description'], $detail['durationMs'], $detail['available']]);
        self::assertSame([0, 60_000, 120_000], array_column($detail['files'], 'startMs'));
        self::assertSame(['publicId', 'startMs', 'durationMs'], array_keys($detail['files'][0]));
        self::assertSame([[null, 0], [null, 60_000], ['Arrival', 120_000], ['Winter', 140_000]], array_map(
            static fn (array $chapter): array => [$chapter['title'], $chapter['startMs']],
            $detail['chapters'],
        ));

        $playing = array_filter($files, static fn ($file): bool => $file->getState()->position !== null);
        $this->removeFromDisk($playing[1]);
        $shorter = $this->read($path);
        self::assertSame([120_000, 2], [$shorter['durationMs'], count($shorter['files'])]);

        $this->removeFromDisk(...$playing);
        self::assertSame(404, $this->statusOf($path), 'Only a damaged file is there.');
    }

    #[TestWith(['sort=length'])]
    #[TestWith(['library=nowhere'])]
    #[TestWith(['page=0'])]
    #[TestWith(['limit=101'])]
    public function testInvalidParametersAreRefused(string $query): void
    {
        self::assertSame(400, $this->statusOf('/api/audiobooks?' . $query));
    }

    /**
     * @param list<string> $authors
     * @param list<string> $narrators
     */
    private function named(string $title, array $authors = [], ?string $series = null, ?string $place = null, array $narrators = []): Audiobook
    {
        return $this->book($this->library, new BookFacts(title: $title, authors: $authors, narrators: $narrators, series: $series, place: $place), [$title . '.mp3']);
    }

    /** @return list<string> */
    private function titles(string $query): array
    {
        return array_column($this->read('/api/audiobooks?' . $query), 'title');
    }

    /** @return list<string> */
    private function names(string $path): array
    {
        return array_column($this->read('/api/audiobooks/' . $path), 'name');
    }

    /** @return array<mixed> */
    private function read(string $path): array
    {
        return $this->assertJsonResponse($this->authenticatedRequest('GET', $path, $this->member), 200, 'data')['data'];
    }

    private function statusOf(string $path): int
    {
        return $this->authenticatedRequest('GET', $path, $this->member)->getStatusCode();
    }
}
