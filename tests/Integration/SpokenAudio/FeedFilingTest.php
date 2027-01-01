<?php

declare(strict_types=1);

namespace App\Tests\Integration\SpokenAudio;

use App\Shared\Application\Port\SleeperInterface;
use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Application\Port\PodcastFeedStoreInterface;
use App\SpokenAudio\Application\Service\FeedFiling;
use App\SpokenAudio\Domain\Model\PodcastFeed;
use App\SpokenAudio\Domain\Model\PodcastShow;
use App\SpokenAudio\Domain\Repository\PodcastRepositoryInterface;
use App\SpokenAudio\Domain\ValueObject\EpisodeFacts;
use App\SpokenAudio\Domain\ValueObject\EpisodeField;
use App\SpokenAudio\Domain\ValueObject\FeedAddress;
use App\SpokenAudio\Domain\ValueObject\FeedRefusal;
use App\SpokenAudio\Domain\ValueObject\ShowFacts;
use App\SpokenAudio\Domain\ValueObject\ShowField;
use App\SpokenAudio\Infrastructure\Doctrine\PodcastFeedStore;
use App\SpokenAudio\Infrastructure\Feed\FeedReader;
use App\Tests\Functional\SpokenAudio\BuildsPodcastLibrary;
use App\Tests\Functional\TestCase;
use DateTimeImmutable;
use Symfony\Component\Clock\NativeClock;

/** What a feed says, as the database has it afterwards. */
final class FeedFilingTest extends TestCase
{
    use BuildsPodcastLibrary;

    private const string ADDRESS = 'https://media.baander.app/havnesnak.xml?key=hemmelig';

    private PodcastShow $show;
    private PodcastFeed $feed;

    protected function setUp(): void
    {
        parent::setUp();
        $library = $this->podcastLibrary()->getId();
        $this->show = PodcastShow::create($library, null, new ShowFacts('Havnesnak'));
        $this->podcasts()->addShow($this->show);
        $address = FeedAddress::fromText(self::ADDRESS);
        self::assertInstanceOf(FeedAddress::class, $address);
        $this->feed = PodcastFeed::create($this->show->getId(), $library, $address, null, new DateTimeImmutable());
        $this->feeds()->add($this->feed);
    }

    public function testAFeedBecomesAShowWithEpisodesThatHaveNoFile(): void
    {
        $this->read((string) file_get_contents(dirname(__DIR__, 2) . '/Fixtures/Podcasts/feeds/havnesnak.xml'));

        self::assertSame(
            ['title' => 'Havnesnak', 'author' => 'Ghita Nørby & Ove Sprogøe', 'description' => "Om skibe, kajer og kaffe.\nHver torsdag.", 'folder' => null],
            $this->connection()->fetchAssociative('SELECT title, author, description, folder FROM podcast_shows'),
        );
        self::assertSame(
            [
                ['Den gamle mole', '2026-12-31', 'feed', 2, 7, 3_723_000, 'awaited', null, 'havnesnak-3', 'https://media.baander.app/3.mp3?key=hemmelig&from=feed', 'none'],
                ['Fyret & tågen', '2026-12-24', 'feed', null, null, 2_580_000, 'awaited', null, 'havnesnak-2', 'https://media.baander.app/2.mp3?key=hemmelig', 'none'],
                ['Kajen før jul', '2026-12-17', 'feed', null, null, 2_410_000, 'awaited', null, 'havnesnak-1', 'https://media.baander.app/1.m4a', 'none'],
            ],
            $this->connection()->fetchAllNumeric(<<<'SQL'
                SELECT title, published_on, date_source, season, number, length_ms, condition, path, guid, address, state
                FROM podcast_episodes JOIN podcast_enclosures ON episode_id = id ORDER BY published_at DESC
                SQL),
        );
    }

    public function testAChangeInTheFeedChangesTheSameEpisode(): void
    {
        $this->readItems(['a' => ['Molen', 1], 'b' => ['Kajen', 2]]);
        $before = $this->publicIds();
        $written = $this->connection()->fetchFirstColumn('SELECT updated_at FROM podcast_episodes ORDER BY guid');

        $this->readItems(['a' => ['Den gamle mole', 3, 'https://cdn.baander.app/ny.mp3'], 'b' => ['Kajen', 2], 'c' => ['Broen', 4]]);

        self::assertSame($before, array_intersect_key($this->publicIds(), $before));
        self::assertSame(
            [['a', 'Den gamle mole', '2026-12-03', 'https://cdn.baander.app/ny.mp3'], ['b', 'Kajen', '2026-12-02', 'https://media.baander.app/b.mp3'], ['c', 'Broen', '2026-12-04', 'https://media.baander.app/c.mp3']],
            $this->connection()->fetchAllNumeric('SELECT guid, title, published_on, address FROM podcast_episodes JOIN podcast_enclosures ON episode_id = id ORDER BY guid'),
        );
        self::assertSame($written[1], $this->connection()->fetchOne("SELECT updated_at FROM podcast_episodes WHERE guid = 'b'"), 'What did not change is not written.');
    }

    public function testEpisodesAreKnownAgainWhenAllTheirIdsChange(): void
    {
        $this->readItems(['a' => ['Molen', 1], 'b' => ['Kajen', 2], 'c' => ['Broen', 3]]);
        ['a' => $a, 'b' => $b, 'c' => $c] = $this->publicIds();

        // The first is known by its file, the second by title and day, and the third left the feed.
        $this->readItems(['x' => ['Mole', 5, 'https://media.baander.app/a.mp3'], 'y' => ['KAJEN', 2, 'https://cdn.baander.app/y.mp3'], 'z' => ['Fyret', 6]]);

        $now = $this->publicIds();
        self::assertSame([$a, $b, $c], [$now['x'], $now['y'], $now['c']]);
        self::assertCount(4, $now);
    }

    public function testAnEpisodeThatLeftTheFeedStays(): void
    {
        $this->readItems(['a' => ['Molen', 1], 'b' => ['Kajen', 2]]);
        $this->readItems(['b' => ['Kajen', 2]]);

        self::assertSame(['a', 'b'], $this->connection()->fetchFirstColumn('SELECT guid FROM podcast_episodes ORDER BY guid'));
    }

    public function testWhatAnAdministratorCorrectedStays(): void
    {
        $this->readItems(['a' => ['Molen', 1]]);
        $episode = $this->podcasts()->findEpisode(Uuid::fromString($this->connection()->fetchOne('SELECT id FROM podcast_episodes')));
        self::assertNotNull($episode);
        $episode->correct(new EpisodeFacts(title: 'Rettet'), [EpisodeField::Title]);
        $this->podcasts()->saveEpisode($episode);
        $this->show->correct(new ShowFacts('Rettet show'), [ShowField::Title]);
        $this->podcasts()->saveShow($this->show);

        $this->readItems(['a' => ['Broen', 9]], 'Nyt navn');

        self::assertSame(['Rettet', 'rettet', '2026-12-09'], $this->connection()->fetchNumeric('SELECT title, search_key, published_on FROM podcast_episodes'));
        self::assertSame('Rettet show', $this->connection()->fetchOne('SELECT title FROM podcast_shows'));
    }

    public function testAnEntryWithoutADateHasTheTimeAtWhichItWasSeenFirst(): void
    {
        $this->readItems(['a' => ['Molen', null]]);
        $first = $this->connection()->fetchNumeric('SELECT published_at, date_source FROM podcast_episodes');
        self::assertIsArray($first);
        self::assertSame('seen', $first[1]);
        self::assertEqualsWithDelta(time(), new DateTimeImmutable($first[0])->getTimestamp(), 60);

        $this->readItems(['a' => ['Den gamle mole', null]]);
        self::assertSame($first, $this->connection()->fetchNumeric('SELECT published_at, date_source FROM podcast_episodes'));

        $this->readItems(['a' => ['Den gamle mole', 5]]);
        self::assertSame(['2026-12-05', 'feed'], $this->connection()->fetchNumeric('SELECT published_on, date_source FROM podcast_episodes'));
    }

    public function testEntriesWithoutDatesStandInTheOrderOfTheFeed(): void
    {
        $this->readItems(['c' => ['Nyeste', null], 'b' => ['Midt', null], 'a' => ['Ældste', null]]);

        self::assertSame(['c', 'b', 'a'], $this->connection()->fetchFirstColumn('SELECT guid FROM podcast_episodes ORDER BY published_at DESC, id DESC'));
    }

    public function testNoTextNamesAnAddressThatCanHoldAKey(): void
    {
        $notes = 'Hør den på https://media.baander.app/a.mp3 eller i ' . self::ADDRESS . ' eller https://typed.baander.app/feed?me';
        $this->read("<rss><channel><title>Havnesnak</title><description>{$this->escaped($notes)}</description><item><guid>a</guid><title>Molen</title><description>{$this->escaped($notes)}</description>"
            . '<enclosure url="https://media.baander.app/a.mp3"/></item></channel></rss>', ['https://typed.baander.app/feed?me']);

        self::assertSame('Hør den på  eller i  eller', $this->connection()->fetchOne('SELECT description FROM podcast_episodes'));
        self::assertSame('Hør den på https://media.baander.app/a.mp3 eller i  eller', $this->connection()->fetchOne('SELECT description FROM podcast_shows'));
    }

    public function testTheNewestFilesAreAskedForAndNotThoseThatWereHere(): void
    {
        $this->readItems(['a' => ['Molen', 1], 'b' => ['Kajen', 2], 'c' => ['Broen', 3], 'd' => ['Fyret', 4]]);
        $this->connection()->executeStatement("UPDATE podcast_enclosures SET kept_at = now() WHERE episode_id = (SELECT id FROM podcast_episodes WHERE guid = 'c')");

        $this->feeds()->askForNewest($this->show->getId(), 3, new DateTimeImmutable());

        self::assertSame(['b', 'd'], $this->connection()->fetchFirstColumn("SELECT guid FROM podcast_episodes JOIN podcast_enclosures ON episode_id = id WHERE state = 'asked' ORDER BY guid"));
    }

    public function testAFeedWhoseIdsChangeWithEachReadingDoesNotGrowWithoutEnd(): void
    {
        $items = static fn (string $round): array => array_combine(
            array_map(static fn (int $number): string => "{$round}-{$number}", range(1, 20)),
            array_map(static fn (int $number): array => ["{$round} {$number}", 1 + $number % 28, "https://media.baander.app/{$round}/{$number}.mp3"], range(1, 20)),
        );
        $this->readItems($items('one'));
        $heard = $this->connection()->fetchOne("SELECT id FROM podcast_episodes WHERE guid = 'one-28' OR guid = 'one-1' LIMIT 1");
        $this->connection()->executeStatement(
            'INSERT INTO listening_positions (id, user_id, podcast_episode_id, offset_ms, time_ms, observed_at) VALUES (gen_random_uuid(), ?, ?, 60000, 60000, now())',
            [$this->createTestUser()->getId()->toString(), $heard],
        );
        $this->readItems($items('two'));

        self::assertSame(10, $this->feeds()->dropOldest($this->show->getId(), 25, 10));
        self::assertSame(5, $this->feeds()->dropOldest($this->show->getId(), 25, 10));

        self::assertSame(25, $this->connection()->fetchOne('SELECT count(*) FROM podcast_episodes'));
        self::assertSame(1, $this->connection()->fetchOne('SELECT count(*) FROM podcast_episodes WHERE id = ?', [$heard]));
    }

    public function testALargeFeedIsFiledInAMoment(): void
    {
        $items = array_map(
            static fn (int $number): string => "<item><guid>{$number}</guid><title>Afsnit {$number}</title><description>" . str_repeat('Om skibe og kajer. ', 50)
                . "</description><enclosure url=\"https://media.baander.app/{$number}.mp3\"/><pubDate>" . gmdate('D, d M Y H:i:s', 1_300_000_000 + 86_400 * $number) . ' GMT</pubDate></item>',
            range(1, 5001),
        );
        $feed = '<rss><channel><title>Havnesnak</title>' . implode('', $items) . '</channel></rss>';
        $begun = hrtime(true);
        $this->read($feed);
        $first = (hrtime(true) - $begun) / 1e9;
        $begun = hrtime(true);
        $this->read($feed);
        $second = (hrtime(true) - $begun) / 1e9;

        self::assertSame([5000, 'Afsnit 2', 'Afsnit 5001'], [
            $this->connection()->fetchOne('SELECT count(*) FROM podcast_episodes'),
            $this->connection()->fetchOne('SELECT title FROM podcast_episodes ORDER BY published_at LIMIT 1'),
            $this->connection()->fetchOne('SELECT title FROM podcast_episodes ORDER BY published_at DESC LIMIT 1'),
        ]);
        self::assertLessThan(15, max($first, $second), sprintf('First %.1f s, again %.1f s', $first, $second));
    }

    public function testAFeedKeepsHowItsReadingGoes(): void
    {
        $now = new DateTimeImmutable('2027-01-01T06:00:00Z');
        $this->feed->wasRead($now, '"7"', null, $now->modify('-2 days'));
        $this->feed->showsPicture('https://media.baander.app/a.jpg');
        $this->feeds()->save($this->feed);
        self::assertEquals($this->feed->getState(), $this->feeds()->find($this->show->getId())?->getState());

        $this->feed->hasFailed($now, FeedRefusal::NoAnswer);
        $this->feed->hasFailed($now->modify('+1 hour'), FeedRefusal::NotFound);
        $this->feeds()->save($this->feed);
        $stored = $this->feeds()->findByAddress($this->feed->getLibraryId(), $this->feed->getAddress())?->getState();
        self::assertSame([2, FeedRefusal::NotFound, '2027-01-01'], [$stored?->failures, $stored?->failure, $stored?->failingSince?->format('Y-m-d')]);
    }

    /** @param array<string, array{0: string, 1: ?int, 2?: string}> $items by their ID: title, day of December and the address of the file */
    private function readItems(array $items, string $title = 'Havnesnak'): void
    {
        $feed = "<rss><channel><title>{$title}</title>";
        foreach ($items as $id => $item) {
            $feed .= "<item><guid>{$id}</guid><title>{$item[0]}</title>" . ($item[1] === null ? '' : sprintf('<pubDate>%02d Dec 2026 06:00:00 GMT</pubDate>', $item[1]))
                . '<enclosure url="' . ($item[2] ?? "https://media.baander.app/{$id}.mp3") . '"/></item>';
        }
        $this->read("{$feed}</channel></rss>");
    }

    /** @param list<string> $addresses */
    private function read(string $feed, array $addresses = []): void
    {
        $path = tempnam(sys_get_temp_dir(), 'feed-') ?: throw new \RuntimeException('No temporary file.');
        file_put_contents($path, $feed);
        $clock = new NativeClock();
        $read = new FeedReader($clock, $this->createStub(SleeperInterface::class))->read($path);
        $this->connection()->transactional(function () use ($clock, $read, $addresses): void {
            $this->podcasts()->lockLibrary($this->show->getLibraryId());
            new FeedFiling($this->podcasts(), $this->feeds(), $clock)->file($this->show, $this->feed, $read, $addresses);
        });
        unlink($path);
    }

    /** @return array<string, string> */
    private function publicIds(): array
    {
        return $this->connection()->fetchAllKeyValue('SELECT guid, public_id FROM podcast_episodes ORDER BY guid');
    }

    private function escaped(string $text): string
    {
        return htmlspecialchars($text);
    }

    private function feeds(): PodcastFeedStoreInterface
    {
        return new PodcastFeedStore($this->connection());
    }
}
