<?php

declare(strict_types=1);

namespace App\Tests\Functional\SpokenAudio;

use App\Library\Application\Port\KeptLibraryInterface;
use App\Library\Domain\Model\Library;
use App\Shared\Domain\Model\PublicId;
use App\SpokenAudio\Application\Command\ReadDueFeedsCommand;
use App\SpokenAudio\Application\Message\FetchEpisodesMessage;
use App\SpokenAudio\Application\Port\EpisodeQueueInterface;
use App\SpokenAudio\Application\Port\PodcastCoverStoreInterface;
use App\SpokenAudio\Application\Service\EpisodeStorage;
use App\SpokenAudio\Application\Settings\SpokenAudioSettingDefinitions;
use App\Tests\Fixtures\Podcasts\PodcastPublisher;
use App\Tests\Fixtures\SpokenAudio\SpokenMp3;
use App\Tests\Functional\TestCase;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\MessageBusInterface;

/** How the files of episodes come, what of them counts, and how they go. */
final class EpisodeFetchingTest extends TestCase
{
    use FollowsPodcasts;

    private const string FEED = 'https://media.baander.app/havnesnak.xml';
    private const string FILE = 'https://media.baander.app/a.mp3';

    private Library $library;
    private string $show;

    public function testTheFeedComesBeforeTheFileWhichGivesTheRest(): void
    {
        $this->publisher->answers[self::FILE] = SpokenMp3::bytes('a', ['title' => 'In the file', 'comment' => 'Notes of the file'], 2400, self::png(), ['Ud af havnen', 'Hjem igen']);
        $this->follow(['a' => ['Molen', 1]], '<image><url>https://media.baander.app/cover.png</url></image>');

        $episode = $this->connection()->fetchAssociative('SELECT title, date_source, description, length_ms, codec, condition, cover_image_id, relative_path, public_id FROM podcast_episodes');
        self::assertIsArray($episode);
        self::assertSame(['Molen', 'feed', 'Notes of the file', 'mp3', 'readable'], [$episode['title'], $episode['date_source'], $episode['description'], $episode['codec'], $episode['condition']]);
        self::assertGreaterThan(2000, $episode['length_ms']);
        self::assertSame("{$episode['public_id']}.mp3", $episode['relative_path']);
        self::assertSame(['Ud af havnen', 'Hjem igen'], $this->connection()->fetchFirstColumn('SELECT title FROM podcast_chapters ORDER BY position'));
        $cover = $this->connection()->fetchOne('SELECT cover_image_id FROM podcast_shows');
        self::assertNotNull($cover);
        self::assertNotNull($episode['cover_image_id']);
        self::assertNotSame($cover, $episode['cover_image_id']);

        // The next reading keeps what the file gave, and the show its picture.
        $this->readAgain(['a' => ['Den gamle mole', 1]], '<image><url>https://media.baander.app/cover.png</url></image>');
        self::assertSame(['Den gamle mole', 'Notes of the file'], $this->connection()->fetchNumeric('SELECT title, description FROM podcast_episodes'));
        self::assertSame($cover, $this->connection()->fetchOne('SELECT cover_image_id FROM podcast_shows'));
    }

    public function testALongFileComesInSeveralTurnsAndIsFiledOnce(): void
    {
        $this->publisher->pace = 2.0;
        $file = self::longFile();
        $asked = [];
        $this->publisher->answers[self::FILE] = self::inParts($file, static function (int $from) use (&$asked): void { $asked[] = $from; });

        $this->follow(['a' => ['Molen', 1]]);

        self::assertGreaterThan(2, count($asked));
        self::assertSame($asked, array_unique($asked));
        self::assertSame([['kept', 0, 0, strlen($file)]], $this->connection()->fetchAllNumeric('SELECT state, attempts, part_bytes, episode.size FROM podcast_enclosures JOIN podcast_episodes episode ON id = episode_id'));
        self::assertSame([hash('xxh3', $file)], array_map(fn (string $name): string => (string) hash_file('xxh3', "{$this->library->getPath()->toString()}/{$name}"), self::files($this->library)));
        self::assertSame(1, $this->connection()->fetchOne('SELECT count(*) FROM library_file_index WHERE available'));
    }

    public function testAPublisherThatSendsNoPartsGetsOneLongTurn(): void
    {
        $this->publisher->pace = 2.0;
        $file = self::longFile();
        $number = 0;
        // Another advertisement in each answer, and so another version.
        $this->publisher->answers[self::FILE] = static function () use ($file, &$number): MockResponse {
            ++$number;

            return new MockResponse(str_split($file, 262_144), ['response_headers' => ["etag: \"{$number}\"", 'content-length: ' . strlen($file)]]);
        };

        $this->follow(['a' => ['Molen', 1]]);

        self::assertSame(3, $number);
        self::assertSame(['kept', true], $this->connection()->fetchNumeric('SELECT state, is_undivided FROM podcast_enclosures'));
    }

    #[TestWith([404, 'not_found', 1])]
    #[TestWith([403, 'refused', 1])]
    #[TestWith([503, 'no_answer', 3])]
    public function testARefusalIsFinalAndSilenceIsTriedAgain(int $status, string $reason, int $attempts): void
    {
        $this->publisher->answers[self::FILE] = static fn (): MockResponse => new MockResponse('', ['http_code' => $status]);

        $this->follow(['a' => ['Molen', 1]]);

        self::assertSame(['failed', $reason, $attempts], $this->connection()->fetchNumeric('SELECT state, failure, attempts FROM podcast_enclosures'));
        self::assertCount($attempts, array_keys($this->publisher->asked, self::FILE, true));

        $this->publisher->answers[self::FILE] = SpokenMp3::bytes('a');
        $this->ask('a');
        self::assertSame(['kept', null], $this->connection()->fetchNumeric('SELECT state, failure FROM podcast_enclosures'));
    }

    public function testWhatDidNotComeForAPassingReasonIsTriedAgainForThreeDays(): void
    {
        $this->publisher->hosts['media.baander.app'] = '1.1.1.1';
        $this->publisher->answers[self::FILE] = SpokenMp3::bytes('a');
        $this->follow(['a' => ['Molen', 1]], deliver: false);
        // The name server is away.
        $this->publisher->hosts['media.baander.app'] = '10.0.0.1';
        $this->deliver();
        self::assertSame(['failed', 'not_public', 3], $this->connection()->fetchNumeric('SELECT state, failure, attempts FROM podcast_enclosures'));
        $this->publisher->hosts['media.baander.app'] = '1.1.1.1';

        $this->readAgain();
        self::assertSame('failed', $this->connection()->fetchOne('SELECT state FROM podcast_enclosures'), 'It waits for an hour.');
        $this->connection()->executeStatement("UPDATE podcast_enclosures SET turned_at = now() - INTERVAL '61 minutes', asked_at = now() - INTERVAL '4 days'");
        $this->readAgain();
        self::assertSame('failed', $this->connection()->fetchOne('SELECT state FROM podcast_enclosures'), 'It ends after three days.');
        $this->connection()->executeStatement("UPDATE podcast_enclosures SET asked_at = now() - INTERVAL '2 days'");
        $this->readAgain();

        self::assertSame('kept', $this->connection()->fetchOne('SELECT state FROM podcast_enclosures'));
    }

    public function testAFileLargerThanItsFeedSaysGetsMoreRoom(): void
    {
        $this->publisher->answers[self::FILE] = self::longFile();
        $this->follow(['a' => ['Molen', 1]], deliver: false);
        $this->connection()->executeStatement('UPDATE podcast_enclosures SET size = 1000');
        // A file that nobody heard takes all of the storage but one mebibyte.
        $this->keepFileOf(1024 ** 3 - 1024 ** 2);
        $this->assertJsonResponse($this->authenticatedRequest('PATCH', '/api/admin/settings', $this->createSuperAdminUser(), ['settings' => [SpokenAudioSettingDefinitions::STORAGE_GIB => 1]]), 200);

        $this->deliver();

        self::assertSame([['a', 'kept'], ['old', 'none']], $this->connection()->fetchAllNumeric('SELECT guid, state FROM podcast_enclosures JOIN podcast_episodes ON id = episode_id ORDER BY guid'));
    }

    public function testNothingGoesWhenThatWouldNotMakeEnoughRoom(): void
    {
        $this->publisher->answers[self::FILE] = self::longFile();
        $this->follow(['a' => ['Molen', 1]], deliver: false);
        $this->connection()->executeStatement('UPDATE podcast_enclosures SET size = ' . strlen(self::longFile()));
        $this->keepFileOf(5 * 1024 ** 2);
        $this->keepFileOf(1024 ** 3 - 6 * 1024 ** 2, 'heard', "now() - INTERVAL '1 minute'");
        $this->assertJsonResponse($this->authenticatedRequest('PATCH', '/api/admin/settings', $this->createSuperAdminUser(), ['settings' => [SpokenAudioSettingDefinitions::STORAGE_GIB => 1]]), 200);

        $this->deliver();

        self::assertSame(
            [['a', 'failed', 'storage_full'], ['heard', 'kept', null], ['old', 'kept', null]],
            $this->connection()->fetchAllNumeric('SELECT guid, state, failure FROM podcast_enclosures JOIN podcast_episodes ON id = episode_id ORDER BY guid'),
        );
    }

    public function testTheKeyOfASubscriberLeavesTheTextsOfTheFile(): void
    {
        $this->publisher->answers[self::FILE . '?auth=Hem4meligNoegle99'] = SpokenMp3::bytes('a', ['comment' => 'Hent den her: https://media.baander.app:443/a.mp3?auth=Hem4meligNoegle99'], chapters: ['Om Hem4meligNoegle99', 'Hjem igen']);

        $this->follow(['a' => ['Molen', 1, self::FILE . '?auth=Hem4meligNoegle99']]);

        self::assertSame('Hent den her:', $this->connection()->fetchOne('SELECT description FROM podcast_episodes'));
        self::assertSame(['Om', 'Hjem igen'], $this->connection()->fetchFirstColumn('SELECT title FROM podcast_chapters ORDER BY position'));
    }

    public function testAValidatorThatNoDatabaseTakesStopsNothing(): void
    {
        $this->publisher->pace = 2.0;
        $file = self::longFile();
        $this->publisher->answers[self::FILE] = static fn (): MockResponse => new MockResponse(str_split($file, 262_144), ['response_headers' => ["etag: \"\xFF\"", 'content-length: ' . strlen($file)]]);

        $this->follow(['a' => ['Molen', 1]]);

        self::assertSame('kept', $this->connection()->fetchOne('SELECT state FROM podcast_enclosures'));
    }

    public function testTwoStoredEpisodesThatGetOneIdDoNotStopTheFeed(): void
    {
        $this->follow(['a' => ['Molen', 1], 'b' => ['Kajen', 2]], deliver: false);
        $twice = str_replace(['<guid>a<', '<guid>b<'], '<guid>samme<', PodcastPublisher::feed('Havnesnak', ['a' => ['Molen', 1], 'b' => ['Kajen', 2], 'c' => ['Broen', 3]]));
        $this->publisher->answers[self::FEED] = $twice;

        $this->readAgain();

        self::assertSame([0, 3], $this->connection()->fetchNumeric('SELECT (SELECT failures FROM podcast_feeds), (SELECT count(*) FROM podcast_episodes)'));
    }

    public function testAFailureBehindTheFilingLeavesTheFile(): void
    {
        $this->publisher->answers[self::FILE] = SpokenMp3::bytes('a', picture: self::png());
        $covers = $this->createStub(PodcastCoverStoreInterface::class);
        $covers->method('findPicturesWithoutImage')->willThrowException(new \RuntimeException('The database is away.'));
        static::getContainer()->set(PodcastCoverStoreInterface::class, $covers);

        $this->follow(['a' => ['Molen', 1]]);

        self::assertSame(['kept', null], $this->connection()->fetchNumeric('SELECT state, failure FROM podcast_enclosures'));
        self::assertCount(1, self::files($this->library));
    }

    public function testAFolderThatIsMissingIsMadeAgain(): void
    {
        $this->publisher->answers[self::FILE] = SpokenMp3::bytes('a');
        $this->follow(['a' => ['Molen', 1]], deliver: false);
        new Filesystem()->remove($this->folders);

        $this->deliver();

        self::assertCount(1, self::files($this->library));
    }

    public function testAnEndedSubscriptionLeavesNoPart(): void
    {
        $this->publisher->answers[self::FILE] = SpokenMp3::bytes('a');
        $this->follow(['a' => ['Molen', 1]], deliver: false);
        $id = $this->connection()->fetchOne('SELECT public_id FROM podcast_episodes');
        file_put_contents("{$this->library->getPath()->toString()}/{$id}.part", 'half');
        touch("{$this->library->getPath()->toString()}/" . new PublicId()->toString() . '.part', time() - 90_000);

        $this->assertNoContentResponse($this->authenticatedRequest('DELETE', "/api/podcasts/shows/{$this->show}/subscription", $this->createAdminUser()));
        self::assertCount(1, self::files($this->library));
        // What a dead worker left goes with the next round, also where no feed is left.
        static::getContainer()->get(EpisodeStorage::class)->tidy();

        self::assertSame([], self::files($this->library));
    }

    public function testAskingForAFileOnItsWayGivesNoNewBeginning(): void
    {
        $this->follow(['a' => ['Molen', 1]], deliver: false);
        $this->connection()->executeStatement("UPDATE podcast_enclosures SET attempts = 2, asked_at = '2026-12-31 12:00:00+00'");
        $id = PublicId::fromString($this->connection()->fetchOne('SELECT public_id FROM podcast_episodes'));

        static::getContainer()->get(EpisodeQueueInterface::class)->ask($id, new DateTimeImmutable());

        self::assertSame(['asked', true, 2, '2026-12-31'], $this->connection()->fetchNumeric("SELECT state, is_wanted, attempts, to_char(asked_at AT TIME ZONE 'UTC', 'YYYY-MM-DD') FROM podcast_enclosures"));
    }

    public function testWhatIsNoAudioIsNotKept(): void
    {
        $this->publisher->answers[self::FILE] = '<html>Please log in</html>';

        $this->follow(['a' => ['Molen', 1]]);

        self::assertSame(['failed', 'not_audio'], $this->connection()->fetchNumeric('SELECT state, failure FROM podcast_enclosures'));
        self::assertSame([], self::files($this->library));
        self::assertSame(['awaited', null], $this->connection()->fetchNumeric('SELECT condition, path FROM podcast_episodes'));
    }

    public function testAPublisherThatTricklesEndsAndTheOthersArriveMeanwhile(): void
    {
        $this->publisher->pace = 5.0;
        $this->publisher->answers[self::FILE] = static fn (): MockResponse => new MockResponse(array_fill(0, 100, str_repeat('x', 1000)), ['response_headers' => ['content-length: 100000']]);
        $this->publisher->answers['https://media.baander.app/b.mp3'] = SpokenMp3::bytes('b');

        $this->follow(['a' => ['Molen', 2], 'b' => ['Kajen', 1]]);

        self::assertSame([['a', 'failed', 'too_slow'], ['b', 'kept', null]], $this->connection()->fetchAllNumeric('SELECT guid, state, failure FROM podcast_enclosures JOIN podcast_episodes ON id = episode_id ORDER BY guid'));
        self::assertCount(1, self::files($this->library));
    }

    public function testAFileWhoseAddressChangesOnItsWayIsNotFiled(): void
    {
        $this->publisher->answers[self::FILE] = function (): MockResponse {
            $this->connection()->executeStatement("UPDATE podcast_enclosures SET address = 'https://media.baander.app/ny.mp3'");

            return new MockResponse(SpokenMp3::bytes('a'));
        };
        $this->publisher->answers['https://media.baander.app/ny.mp3'] = SpokenMp3::bytes('ny', [], 4800);

        $this->follow(['a' => ['Molen', 1]]);

        self::assertSame(hash('xxh3', SpokenMp3::bytes('ny', [], 4800)), $this->connection()->fetchOne('SELECT hash FROM podcast_episodes'));
        self::assertCount(1, self::files($this->library));
    }

    public function testAFileThatADeadWorkerLeftIsFiledWithoutARequest(): void
    {
        $this->follow(['a' => ['Molen', 1]], deliver: false);
        $id = $this->connection()->fetchOne('SELECT public_id FROM podcast_episodes');
        file_put_contents("{$this->library->getPath()->toString()}/{$id}.mp3", SpokenMp3::bytes('a'));
        $this->connection()->executeStatement("UPDATE podcast_enclosures SET state = 'fetching'");

        $this->deliver();

        self::assertSame('kept', $this->connection()->fetchOne('SELECT state FROM podcast_enclosures'));
        self::assertNotContains(self::FILE, $this->publisher->asked);
    }

    public function testTheFileThatNobodyHeardForTheLongestTimeMakesRoom(): void
    {
        foreach (['a', 'b', 'c', 'd'] as $guid) {
            $this->publisher->answers["https://media.baander.app/{$guid}.mp3"] = SpokenMp3::bytes($guid);
        }
        $this->follow(['a' => ['Molen', 1], 'b' => ['Kajen', 2], 'c' => ['Broen', 3], 'd' => ['Fyret', 4]]);
        $member = $this->createTestUser('listener@baander.app', 'Ghita Nørby');
        // One is heard today, one was long ago, and one never.
        $this->connection()->executeStatement("UPDATE podcast_enclosures SET kept_at = now() - INTERVAL '90 days' WHERE state = 'kept'");
        foreach (['d' => '1 hour', 'c' => '30 days'] as $guid => $ago) {
            $this->connection()->executeStatement(
                "INSERT INTO listening_positions (id, user_id, podcast_episode_id, offset_ms, time_ms, observed_at) SELECT gen_random_uuid(), :member, id, 1000, 1000, now() - CAST(:ago AS interval) FROM podcast_episodes WHERE guid = :guid",
                ['member' => $member->getId()->toString(), 'ago' => $ago, 'guid' => $guid],
            );
        }
        $storage = static::getContainer()->get(EpisodeStorage::class);
        $queue = static::getContainer()->get(EpisodeQueueInterface::class);
        $order = [];
        while (($next = $queue->firstToGo(new DateTimeImmutable())) !== null) {
            $order[] = $this->connection()->fetchOne('SELECT guid FROM podcast_episodes WHERE id = ?', [$next->episode->toString()]);
            $storage->release($next);
        }

        self::assertSame(['b', 'c'], $order);
        self::assertSame(
            [['a', 'none', 'awaited'], ['b', 'none', 'awaited'], ['c', 'none', 'awaited'], ['d', 'kept', 'readable']],
            $this->connection()->fetchAllNumeric('SELECT guid, state, condition FROM podcast_enclosures JOIN podcast_episodes ON id = episode_id ORDER BY guid'),
        );
        self::assertCount(1, self::files($this->library));
        self::assertSame(2, $this->connection()->fetchOne('SELECT count(*) FROM listening_positions'));
        self::assertSame(1, $this->connection()->fetchOne('SELECT count(*) FROM library_file_index'));

        // What had to go is not fetched ahead again, and comes when somebody asks.
        $this->readAgain(['a' => ['Molen', 1], 'b' => ['Kajen', 2], 'c' => ['Broen', 3], 'd' => ['Fyret', 4]]);
        self::assertCount(1, self::files($this->library));
        $this->ask('c');
        self::assertSame('kept', $this->connection()->fetchOne("SELECT state FROM podcast_enclosures JOIN podcast_episodes ON id = episode_id WHERE guid = 'c'"));
    }

    public function testAFeedThatDoesNotAnswerKeepsItsShowAndIsAskedMoreRarely(): void
    {
        $this->publisher->answers[self::FILE] = SpokenMp3::bytes('a');
        $this->follow(['a' => ['Molen', 1]]);
        $this->publisher->answers[self::FEED] = static fn (): MockResponse => new MockResponse('', ['http_code' => 500]);

        $this->readAgain();
        $this->readAgain();

        self::assertSame([2, 'no_answer', true, true], $this->connection()->fetchNumeric(
            "SELECT failures, failure, failing_since IS NOT NULL, next_read_at > now() + INTERVAL '90 minutes' FROM podcast_feeds",
        ));
        self::assertSame(1, $this->connection()->fetchOne("SELECT count(*) FROM podcast_episodes WHERE condition = 'readable'"));
    }

    public function testAScanAsksAlsoAFeedThatIsAskedNoMore(): void
    {
        $this->publisher->answers[self::FILE] = SpokenMp3::bytes('a');
        $this->follow(['a' => ['Molen', 1]]);
        $this->publisher->answers[self::FEED] = static fn (): MockResponse => new MockResponse('', ['http_code' => 410]);
        $this->readAgain();
        self::assertSame(['gone', null], $this->connection()->fetchNumeric('SELECT failure, next_read_at FROM podcast_feeds'));
        $this->publisher->answers[self::FEED] = PodcastPublisher::feed('Havnesnak', ['a' => ['Molen', 1], 'b' => ['Kajen', 2]]);
        $this->publisher->answers['https://media.baander.app/b.mp3'] = SpokenMp3::bytes('b');

        static::getContainer()->get(KeptLibraryInterface::class)->lookForNewTitles($this->library->getId());
        $this->deliver();

        self::assertSame([null, 0], $this->connection()->fetchNumeric('SELECT failure, failures FROM podcast_feeds'));
        self::assertCount(2, self::files($this->library));
    }

    public function testAMovedFeedIsFollowedAndAStrangeAddressIsNot(): void
    {
        $this->follow(['a' => ['Molen', 1]]);
        $this->publisher->answers['https://ny.baander.app/feed'] = PodcastPublisher::feed('Havnesnak', ['a' => ['Molen', 1], 'b' => ['Kajen', 2]]);
        $this->readAgain(['a' => ['Molen', 1]], '<itunes:new-feed-url xmlns:itunes="http://www.itunes.com/dtds/podcast-1.0.dtd">https://ny.baander.app/ingenting</itunes:new-feed-url>');
        self::assertSame(self::FEED, $this->connection()->fetchOne('SELECT address FROM podcast_feeds'));

        $this->readAgain(['a' => ['Molen', 1]], '<itunes:new-feed-url xmlns:itunes="http://www.itunes.com/dtds/podcast-1.0.dtd">https://ny.baander.app/feed</itunes:new-feed-url>');

        self::assertSame('https://ny.baander.app/feed', $this->connection()->fetchOne('SELECT address FROM podcast_feeds'));
        self::assertSame(2, $this->connection()->fetchOne('SELECT count(*) FROM podcast_episodes'));
    }

    /** @param array<string, array{string, int, 2?: string}> $episodes */
    private function follow(array $episodes, string $more = '', bool $deliver = true): void
    {
        $member = $this->createTestUser(name: 'Ove Sprogøe');
        $this->library = $this->keptLibrary($member);
        $this->publisher->answers[self::FEED] = PodcastPublisher::feed('Havnesnak', $episodes, $more);
        $this->publisher->answers['https://media.baander.app/cover.png'] = self::png(160);
        $this->show = $this->subscribe($member, $this->library, self::FEED, 201);
        if ($deliver) {
            $this->deliver();
        }
    }

    /** @param ?array<string, array{string, int, 2?: string}> $episodes what the feed says now */
    private function readAgain(?array $episodes = null, string $more = ''): void
    {
        if ($episodes !== null) {
            $this->publisher->answers[self::FEED] = PodcastPublisher::feed('Havnesnak', $episodes, $more);
        }
        $this->connection()->executeStatement('UPDATE podcast_feeds SET next_read_at = now() - INTERVAL \'1 minute\'');
        static::getContainer()->get(MessageBusInterface::class)->dispatch(new ReadDueFeedsCommand());
        $this->deliver();
    }

    /** Stores an episode whose file the server fetched long ago, without the file itself. */
    private function keepFileOf(int $bytes, string $guid = 'old', string $keptAt = "now() - INTERVAL '90 days'"): void
    {
        $episode = ['guid' => $guid, 'id' => new PublicId()->toString(), 'bytes' => $bytes];
        $this->connection()->executeStatement(
            "INSERT INTO podcast_episodes (id, public_id, show_id, library_id, path, relative_path, hash, size, condition, length_ms, audio_hash, tags, title, search_key, sort_key, published_at, published_on, date_source, guid, described, locked_fields, created_at, updated_at)
             SELECT gen_random_uuid(), :id, show_id, library_id, '/storage/' || :id, :id, :id, :bytes, 'readable', 1000, :id, '[]', 'Gammel', 'gammel', '', now() - INTERVAL '1 year', '2026-01-01', 'feed', :guid, '[]', '[]', now(), now() FROM podcast_episodes LIMIT 1",
            $episode,
        );
        $this->connection()->executeStatement(
            "INSERT INTO podcast_enclosures (episode_id, show_id, key, address, state, kept_at, is_wanted) SELECT id, show_id, :guid, 'https://media.baander.app/old.mp3', 'kept', {$keptAt}, TRUE FROM podcast_episodes WHERE guid = :guid",
            ['guid' => $guid],
        );
    }

    private function ask(string $guid): void
    {
        $id = PublicId::fromString($this->connection()->fetchOne('SELECT public_id FROM podcast_episodes WHERE guid = ?', [$guid]));
        static::getContainer()->get(EpisodeQueueInterface::class)->ask($id, new DateTimeImmutable());
        static::getContainer()->get(MessageBusInterface::class)->dispatch(new FetchEpisodesMessage());
        $this->deliver();
    }

    private static function longFile(): string
    {
        return SpokenMp3::bytes('long', [], 2_000_000);
    }

    /** @param \Closure(int): void $note gets where each answer begins */
    private static function inParts(string $file, \Closure $note): \Closure
    {
        return static function (array $options) use ($file, $note): MockResponse {
            $from = (int) substr($options['normalized_headers']['range'][0] ?? 'range: bytes=0', strlen('range: bytes='));
            $note($from);
            $size = strlen($file);

            return new MockResponse(str_split(substr($file, $from), 262_144), [
                'http_code' => $from > 0 ? 206 : 200,
                'response_headers' => ['etag: "1"', 'content-length: ' . ($size - $from), ...($from > 0 ? ["content-range: bytes {$from}-" . ($size - 1) . "/{$size}"] : [])],
            ]);
        };
    }
}
