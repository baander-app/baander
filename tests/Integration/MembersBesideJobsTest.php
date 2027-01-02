<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Auth\Domain\Model\User;
use App\Auth\Domain\Repository\UserRepositoryInterface;
use App\Catalog\Application\Command\MusicBrainzMatch\ApplyMatchCommand;
use App\Catalog\Application\CommandHandler\MusicBrainzMatch\ApplyMatchHandler;
use App\Catalog\Application\Dto\KnownVideoFiles;
use App\Catalog\Application\Message\RefreshVideoMatchMessage;
use App\Catalog\Application\Port\ArtistPortInterface;
use App\Catalog\Application\Port\PersonArtistLinkPortInterface;
use App\Catalog\Application\Port\VideoMatchRefreshStoreInterface;
use App\Catalog\Application\QueryHandler\MusicBrainzMatch\MatchComparisonBuilder;
use App\Catalog\Application\QueryHandler\MusicBrainzMatch\MatchSnapshots;
use App\Catalog\Application\MessageHandler\SyncArtistHandler;
use App\Catalog\Application\Service\ArtistSyncQueue;
use App\Catalog\Application\Service\MusicBrainzMatch\ArtistMatchWriter;
use App\Catalog\Application\Service\MusicBrainzMatch\CandidateScorer;
use App\Catalog\Application\Service\MusicBrainzMatch\MatchCandidate;
use App\Catalog\Application\Service\TvLibraryIngest;
use App\Catalog\Application\Service\VideoFileIngest;
use App\Catalog\Domain\Repository\VideoRepositoryInterface;
use App\Catalog\Infrastructure\Doctrine\DbalIntroAnalysisRuns;
use App\Library\Application\Message\DiscoveredFile;
use App\Library\Application\Port\DiscBackupObservationPortInterface;
use App\Library\Application\MusicScanner;
use App\Library\Application\Port\LibraryMediaFilesInterface;
use App\Library\Application\Service\LibraryScanLease;
use App\Library\Domain\Repository\LibraryRepositoryInterface;
use App\Metadata\Application\DTO\Video\VideoKind;
use App\Metadata\Application\Message\SyncArtistMessage;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\SpokenAudio\Application\Command\SubscribeToPodcastCommand;
use App\SpokenAudio\Infrastructure\Doctrine\LibraryLock;
use App\Tests\Fixtures\Auth\SessionRequestRaces;
use App\Tests\Fixtures\Auth\SignedDpopProof;
use App\Tests\Fixtures\Catalog\ArtistSyncRace;
use App\Tests\Fixtures\Catalog\InMemoryQueuedArtistSyncs;
use App\Tests\Fixtures\Catalog\MatchApplyRace;
use App\Tests\Fixtures\Catalog\SeriesOnDisk;
use App\Tests\Fixtures\Podcasts\FollowedPodcast;
use App\Tests\Fixtures\Podcasts\PodcastPublisher;
use App\Tests\Fixtures\QuickPassword;
use App\Tests\Fixtures\Shared\JobKernel;
use App\Tests\Unit\Catalog\Application\QueryHandler\MusicBrainzMatch\FakeMusicBrainzLookup;
use App\Transcode\Application\Command\CreateTranscodeSessionCommand;
use App\Transcode\Application\Port\VideoProbePortInterface;
use App\Transcode\Domain\Model\TranscodeSession;
use App\Transcode\Domain\ValueObject\AudioProfile;
use App\Transcode\Domain\ValueObject\PresentationSelection;
use App\Transcode\Domain\ValueObject\QualityTier;
use App\Transcode\Domain\ValueObject\VideoProbeResult;
use Baander\HttpClient\PublicDownload;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * While a job holds everything that it locks, a member goes on with the very titles that it works on. The job runs in a
 * worker's kernel, and before each of its commits the member's requests run in the kernel of the web server, whose
 * session waits 100 milliseconds for a lock at most.
 */
final class MembersBesideJobsTest extends TestCase
{
    use SessionRequestRaces;

    private const string MUSICIAN = '11111111-2222-4333-8444-555555555555';

    private JobKernel $worker;
    private JobKernel $subscribing;
    private PodcastPublisher $publisher;
    private User $member;
    private SignedDpopProof $key;
    private string $token = '';
    private SeriesOnDisk $series;

    /** @var array{id: string, publicId: string, video: string, videoId: string} */
    private array $episode;

    /** @var array<string, array{string, string}> the ID and the public ID of what a job can work on */
    private array $own = [];
    private FollowedPodcast $podcast;
    private string $folder;
    private int $turn = 0;
    private ?\Throwable $failure = null;

    public static function tearDownAfterClass(): void
    {
        self::removeRaceDirectory();
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        $this->bootRaceKernel();
        $this->publisher = new PodcastPublisher();
        $this->worker = $this->jobKernel();
        $this->subscribing = $this->jobKernel();
        $email = bin2hex(random_bytes(8)) . '@baander.app';
        $id = Uuid::v7()->toString();
        $this->observer()->executeStatement(
            "INSERT INTO users (id, public_id, name, email, password, email_verified_at, created_at, updated_at) VALUES (?, ?, 'Ghita Nørby', ?, ?, now(), now(), now())",
            [$id, new PublicId()->toString(), $email, QuickPassword::hash(self::PASSWORD)],
        );
        $users = $this->kernel->getContainer()->get('oauth.acceptance.users');
        self::assertInstanceOf(UserRepositoryInterface::class, $users);
        $this->member = $users->findByUuid(Uuid::fromString($id)) ?? self::fail('The member exists.');
        $this->series = SeriesOnDisk::insert($this->observer());
        $this->episode = $this->series->episode('Matador S01E01.mkv', 1);
        $this->series->episode('Matador S01E02.mkv', 2);
        $this->folder = sys_get_temp_dir() . '/baander-beside-' . bin2hex(random_bytes(6));
        new Filesystem()->mkdir($this->folder);
        $this->own = $this->music();
        $this->podcast = FollowedPodcast::insert($this->observer());
        foreach ([$this->series->library->toString(), $this->own['music'][0], $this->podcast->library->toString()] as $library) {
            $this->observer()->executeStatement('INSERT INTO user_library_access (user_id, library_id) VALUES (?, ?)', [$id, $library]);
        }
        $this->signInAgain();
        foreach ([$this->connection, $this->subscribing->connection()] as $session) {
            $session->executeStatement("SET lock_timeout = '100ms'");
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->folder)) {
            new Filesystem()->remove($this->folder);
        }
        if (isset($this->series)) {
            $this->series->delete();
        }
        if (isset($this->podcast)) {
            $this->podcast->delete();
        }
        if ($this->own !== []) {
            $this->observer()->executeStatement('DELETE FROM libraries WHERE id = ?', [$this->own['music'][0]]);
            $this->observer()->executeStatement('DELETE FROM artists WHERE id = ?', [$this->own['artist'][0]]);
        }
        if (isset($this->member)) {
            $this->observer()->executeStatement('DELETE FROM users WHERE id = ?', [$this->member->getId()->toString()]);
        }
        foreach ([$this->worker ?? null, $this->subscribing ?? null] as $kernel) {
            $kernel?->shutdown();
        }
        $this->shutDownRaceKernel();
        parent::tearDown();
    }

    /** @return iterable<string, array{\Closure(self): void, int}> the job, and how many transactions it has at least */
    public static function jobs(): iterable
    {
        yield 'the first match of a series' => [static function (self $test): void {
            self::assertTrue($test->series->match($test->worker, SeriesOnDisk::metadata(20, credits: 20)));
        }, 4];
        yield 'the first match of a series whose files have absolute numbers' => [static function (self $test): void {
            $test->episode = $test->series->episode('Matador - 3.mkv', null, absolute: 3);
            self::assertTrue($test->series->match($test->worker, SeriesOnDisk::metadata(4)));
            self::assertSame(3, $test->observer()->fetchOne('SELECT episode_number FROM tv_episodes WHERE id = ?', [$test->episode['id']]));
        }, 2];
        yield 'the refresh of a matched series' => [static function (self $test): void {
            $test->worker->beforeCommit(null);
            self::assertTrue($test->series->match($test->worker, SeriesOnDisk::metadata(2)));
            $test->lookAround();
            self::assertTrue($test->series->refresh(
                $test->worker,
                new RefreshVideoMatchMessage(VideoKind::Series, $test->series->id, Uuid::v7(), new DateTimeImmutable('+1 second')),
                SeriesOnDisk::metadata(2),
            ));
        }, 1];
        yield 'an import of episodes' => [static fn (self $test) => $test->importEpisodes(), 1];
        yield 'the scan of disc backups' => [static function (self $test): void {
            $test->worker->service(TransactionPortInterface::class)->run(
                static fn () => $test->worker->service(DiscBackupObservationPortInterface::class)->reconcile($test->podcast->library, []),
            );
        }, 1];
        yield 'the details of an artist' => [static fn (self $test) => $test->syncArtist(), 2];
        yield 'the match of an album' => [static fn (self $test) => $test->matchAlbum(), 1];
        yield 'a scan that misses many songs' => [static fn (self $test) => $test->scanWithoutMostSongs(), 3];
        yield 'the reading of a podcast' => [static fn (self $test) => $test->readFeed(), 3];
    }

    /** @param \Closure(self): void $job */
    #[DataProvider('jobs')]
    public function testAMemberGoesOn(\Closure $job, int $transactions): void
    {
        $this->lookAround();
        $before = $this->turn;

        $job($this);

        // A job can go on after a failure, also of what the test does inside its transaction.
        if ($this->failure !== null) {
            throw $this->failure;
        }
        self::assertGreaterThanOrEqual($transactions, $this->turn - $before);
    }

    public function testAMemberGoesOnWhileAnAnalysisIsPublished(): void
    {
        $this->observer()->executeStatement('UPDATE libraries SET intro_analysis_enabled = TRUE WHERE id = ?', [$this->series->library->toString()]);
        $this->observer()->executeStatement('UPDATE videos SET probe = \'{"duration": 1000.0}\' WHERE id = ?', [$this->episode['videoId']]);
        ['season' => $season, 'link' => $link, 'hash' => $hash] = $this->observer()->fetchAssociative(
            <<<'SQL'
                SELECT episode.season_id AS season, link.id AS link, video.hash FROM tv_episodes episode
                JOIN video_placement_episode link ON link.episode_id = episode.id
                JOIN video_placements placement ON placement.id = link.placement_id
                JOIN videos video ON video.id = placement.video_id
                WHERE episode.id = ?
                SQL,
            [$this->episode['id']],
        ) ?: self::fail('The episode has a file.');
        $runs = $this->worker->service(DbalIntroAnalysisRuns::class);
        $runs->requestSeason($this->series->library, Uuid::fromString($season));
        $claim = $runs->claim($this->series->library->toString(), $season);
        self::assertNotNull($claim);

        $this->worker->connection()->transactional(function () use ($runs, $claim, $link, $hash): void {
            self::assertTrue($runs->finish($claim, ['hashes' => [$link => $hash], 'version' => 'intro-v1'], true, [$link => ['source' => 'fingerprint', 'startMs' => 1000, 'endMs' => 60_000]]));
            $this->goOn();
        });

        self::assertSame(1, $this->observer()->fetchOne('SELECT count(*) FROM catalog_intro_decisions WHERE link_id = ?', [$link]));
    }

    /** The folder is part of a unique key of the series, so the import changes it last. */
    public function testAMemberGoesOnWhileARenamedFolderIsImported(): void
    {
        // A member plays an episode that an earlier batch brought or a later one brings.
        $this->episode = $this->series->episode('Matador S01E04.mkv', 4);

        $this->importEpisodes('Matador (1978)', $this->goOn(...));

        self::assertSame('Matador (1978)', $this->observer()->fetchOne('SELECT folder_path FROM tv_series WHERE id = ?', [$this->series->id->toString()]));
    }

    /** The account of a member is free while the member's own request waits for the library. */
    public function testAnEndingSubscriptionThatWaitsKeepsNoMemberFromSigningIn(): void
    {
        $this->observer()->executeStatement('UPDATE podcast_feeds SET added_by = ? WHERE show_id = ?', [$this->member->getId()->toString(), $this->podcast->show]);
        [$session, , $key] = $this->signInWithExportedKey($this->member);
        $adding = $this->worker->connection();
        $adding->beginTransaction();
        try {
            LibraryLock::hold($adding, $this->podcast->library);
            $end = $this->startSessionRequest($key, $session['accessToken'], 'DELETE', "/api/podcasts/shows/{$this->podcast->showId->toString()}/subscription", []);
            self::assertSame('advisory', $this->awaitWaitOn($adding, $end));
            $this->signInAgain();
        } finally {
            $adding->rollBack();
        }

        self::assertContains($this->finish($end)['status'], [200, 204]);
        self::assertSame(0, $this->observer()->fetchOne('SELECT count(*) FROM podcast_shows WHERE id = ?', [$this->podcast->show]));
    }

    private function lookAround(): void
    {
        $this->worker->beforeCommit(function (): void {
            try {
                $this->goOn();
            } catch (\Throwable $failure) {
                throw $this->failure ??= $failure;
            }
        });
    }

    /** What a member does with the titles that the jobs work on. */
    private function goOn(): void
    {
        $this->signInAgain();
        $episode = ['titleKind' => 'episode', 'titleId' => $this->episode['publicId']];
        $progress = $this->request('POST', "/api/activity/videos/{$this->episode['video']}/progress", $episode + [
            'positionSeconds' => 60 + 31 * $this->turn, 'action' => 'progress', 'reportedAt' => new DateTimeImmutable()->format('Y-m-d\TH:i:s.uP'),
        ]);
        $this->succeeds('progress', $progress);
        self::assertTrue(json_decode((string) $progress->getContent(), true)['data']['recorded'] ?? null, (string) $progress->getContent());
        $this->succeeds('a mark', $this->request('PUT', "/api/activity/watched/episode/{$this->episode['publicId']}", ['watched' => $this->turn % 2 === 0]));
        $this->startPlayback();
        foreach (['PUT', 'DELETE'] as $method) {
            $this->succeeds('a love', $this->request($method, "/api/user/artists/loved/{$this->own['artist'][1]}"));
        }
        $this->succeeds('the first play of a song', $this->request('POST', '/api/activity/play', ['songId' => $this->song()]));
        $this->succeeds('the album', $this->request('GET', "/api/albums/{$this->own['album'][1]}"));
        $this->subscribe();
    }

    private function signInAgain(): void
    {
        ++$this->turn;
        $this->ip = sprintf('10.%d.%d.%d', random_int(0, 255), random_int(0, 255), random_int(1, 254));
        $this->key = new SignedDpopProof();
        $session = $this->signIn($this->member, $this->key);
        $refreshed = $this->send('POST', '/api/auth/refresh', json: ['refreshToken' => $session['refreshToken']], headers: [
            'DPoP' => $this->key->createWithNonce('POST', self::ORIGIN . '/api/auth/refresh', $this->nonce()),
        ]);
        $this->succeeds('a refresh', $refreshed);
        $this->token = json_decode((string) $refreshed->getContent(), true, flags: JSON_THROW_ON_ERROR)['data']['accessToken'];
    }

    private function startPlayback(): void
    {
        $session = $this->bus()->dispatch(new CreateTranscodeSessionCommand(
            userId: $this->member->getId(),
            videoId: Uuid::fromString($this->episode['videoId']),
            qualityTier: QualityTier::p720(),
            audioProfile: AudioProfile::streamingStereo(),
            presentation: new PresentationSelection('encode', 'source', 0, 1, 'mp4', 'configuration'),
            awaitAcceptance: false,
        ))->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(TranscodeSession::class, $session);
        $this->observer()->executeStatement('DELETE FROM transcode_jobs WHERE owner_user_id = ?', [$this->member->getId()->toString()]);
    }

    private function subscribe(): void
    {
        $address = "https://media.baander.app/{$this->turn}.xml";
        $this->publisher->answers[$address] = PodcastPublisher::feed("Radio {$this->turn}", ['a' => ['Molen', 1]]);
        $this->subscribing->service(MessageBusInterface::class)->dispatch(
            new SubscribeToPodcastCommand($this->member->getId(), LibraryReadScope::restricted([$this->podcast->library]), $this->podcast->libraryId, $address),
        );
        self::assertSame(1, $this->observer()->fetchOne('SELECT count(*) FROM podcast_feeds WHERE address = ?', [$address]));
    }

    /** @param array<string, mixed>|null $json */
    private function request(string $method, string $path, ?array $json = null): Response
    {
        return $this->send($method, $path, $this->token, $this->key, $json);
    }

    private function succeeds(string $what, Response $response): void
    {
        self::assertTrue($response->isSuccessful(), "Turn {$this->turn}, {$what}: {$response->getStatusCode()} " . $response->getContent());
    }

    /**
     * The known file is probed again, as after an update that reads more of a file, and a new one beside it.
     *
     * @param (\Closure(): void)|null $beforeTheEnd called when all files are filed
     */
    private function importEpisodes(string $folder = 'Matador', ?\Closure $beforeTheEnd = null): void
    {
        $files = [];
        foreach (['Matador S01E01.mkv', 'Matador S01E03.mkv'] as $name) {
            $path = "{$this->series->folder}/{$folder}/{$name}";
            $hash = $this->observer()->fetchOne('SELECT hash FROM library_file_index WHERE path LIKE ?', ["{$this->series->folder}/%/{$name}"]);
            if ($folder !== 'Matador') {
                $this->observer()->executeStatement('UPDATE library_file_index SET available = FALSE WHERE path = ?', ["{$this->series->folder}/Matador/{$name}"]);
            }
            if (!is_string($hash) || $folder !== 'Matador') {
                $hash = is_string($hash) ? $hash : bin2hex(random_bytes(8));
                $this->observer()->executeStatement(
                    "INSERT INTO library_file_index (id, library_id, path, hash, size, extension, modified_at, discovered_at, available) VALUES (gen_random_uuid(), ?, ?, ?, 1, 'mkv', 0, now(), TRUE)",
                    [$this->series->library->toString(), $path, $hash],
                );
            }
            $files[] = new DiscoveredFile($path, "{$folder}/{$name}", 'mkv', 1, 0, $hash);
        }
        $probe = $this->createStub(VideoProbePortInterface::class);
        $probe->method('probeVideo')->willReturn(new VideoProbeResult(1000.0, 1920, 1080, 25.0, null, null, null, 5_000_000, 'h264', 2, 'aac', 48_000, false));
        $episodes = $this->worker->service(TvLibraryIngest::class);
        $library = $this->series->library;

        $result = new VideoFileIngest(
            $this->worker->service(VideoRepositoryInterface::class),
            $probe,
            $this->worker->service(LibraryMediaFilesInterface::class),
            $this->worker->service(TransactionPortInterface::class),
            new NullLogger(),
        )->importBatch(
            $library,
            $files,
            static fn (array $files): KnownVideoFiles => $episodes->prepareBatch($library, $files),
            static fn (DiscoveredFile $file, $video, KnownVideoFiles $known) => $episodes->ingestFile($library, $file, $video, $known),
            static function (KnownVideoFiles $known) use ($episodes, $beforeTheEnd): void {
                $beforeTheEnd?->__invoke();
                $episodes->flush($known);
            },
        );

        self::assertSame(['failures' => [], 'writtenPaths' => array_column($files, 'absolutePath')], ['failures' => $result['failures'], 'writtenPaths' => $result['writtenPaths']]);
    }

    private function syncArtist(): void
    {
        $lookup = new FakeMusicBrainzLookup();
        $lookup->artists[self::MUSICIAN] = ArtistSyncRace::answer(self::MUSICIAN, 'Kai Normann Andersen', 'DK', sortName: 'Andersen, Kai Normann');
        $marks = new InMemoryQueuedArtistSyncs();
        $artists = $this->worker->service(ArtistPortInterface::class);

        new SyncArtistHandler(
            $artists,
            $lookup,
            $this->worker->service(MatchComparisonBuilder::class),
            new ArtistMatchWriter($artists),
            $marks,
            new ArtistSyncQueue($marks, $this->worker->service(MessageBusInterface::class)),
            $this->worker->service(TransactionPortInterface::class),
            new NullLogger(),
            $this->worker->service(PersonArtistLinkPortInterface::class),
        )(new SyncArtistMessage(Uuid::fromString($this->own['artist'][0])));

        self::assertSame(
            ['DK', 'Kai Normann Andersen'],
            $this->observer()->fetchNumeric('SELECT artist.country, person.name FROM artists artist JOIN person_artist_links link ON link.artist_id = artist.id JOIN people person ON person.id = link.person_id WHERE artist.id = ?', [$this->own['artist'][0]]),
        );
    }

    /** The artist that the member loves and plays gets its MusicBrainz ID, and the artist of a duet is merged into it. */
    private function matchAlbum(): void
    {
        [$artist, $album] = [$this->own['artist'][0], $this->own['album']];
        $this->observer()->executeStatement('UPDATE artists SET mbid = NULL WHERE id = ?', [$artist]);
        $duet = MatchApplyRace::insertArtist($this->observer(), 'Kai Normann Andersen, Liva Weel');
        $song = MatchApplyRace::insertSong($this->observer(), $album[0], 'Glemmer du', 1, 180, [$duet, 'Kai Normann Andersen, Liva Weel']);
        $release = MatchApplyRace::releaseOf('Filmmelodier', '1932-09-12', 'Kai Normann Andersen', [['Glemmer du', 180_000, ['Kai Normann Andersen', 'Liva Weel']]]);
        $scored = $this->worker->service(CandidateScorer::class)->scoreRelease($release, $this->worker->service(MatchSnapshots::class)->album($album[1])->localAlbum());

        $applied = $this->worker->service(ApplyMatchHandler::class)(
            ApplyMatchCommand::automatic(Uuid::fromString($album[0]), new MatchCandidate($release, $scored->score, $scored->pairs, [$release])),
        );

        self::assertCount(1, $applied->mergedArtists);
        self::assertSame(MatchApplyRace::artistId('Kai Normann Andersen'), $this->observer()->fetchOne('SELECT mbid FROM artists WHERE id = ?', [$artist]));
        self::assertSame([$artist], $this->observer()->fetchFirstColumn("SELECT artist_id::text FROM artist_song WHERE song_id = ? AND role = 'primary'", [$song]));
        $this->observer()->executeStatement("DELETE FROM artists WHERE name = 'Liva Weel'");
    }

    /** A folder with 700 songs is gone. Meanwhile another worker imports a song of the same library, and the member plays one that vanishes. */
    private function scanWithoutMostSongs(): void
    {
        $library = Uuid::fromString($this->own['music'][0]);
        $libraries = $this->worker->service(LibraryRepositoryInterface::class);
        $scanned = $libraries->findByUuid($library);
        self::assertNotNull($scanned);
        $root = $scanned->getPath()->toString();
        new Filesystem()->dumpFile("{$root}/kept.flac", 'kept');
        $played = $this->song("{$root}/gone/1.flac");
        $this->succeeds('a play', $this->request('POST', '/api/activity/play', ['songId' => $played]));
        $this->observer()->executeStatement(
            "INSERT INTO library_file_index (id, library_id, path, hash, size, extension, modified_at, discovered_at) SELECT gen_random_uuid(), ?, path, hash, 4, 'flac', 0, now() FROM (SELECT ? || n || '.flac', 'hash' || n FROM generate_series(1, 700) n UNION ALL VALUES (?, ?), (?, 'other')) files (path, hash)",
            [$library->toString(), "{$root}/gone/", "{$root}/kept.flac", hash('xxh3', 'kept'), "{$root}/other.flac"],
        );
        new Filesystem()->dumpFile("{$root}/other.flac", 'other');
        $claim = Uuid::v7();
        self::assertTrue($libraries->claimScan($library, $claim, 900)->claimed);
        $this->worker->beforeCommit(function () use ($library, $root, $played): void {
            try {
                $this->goOn();
                $this->succeeds('another play', $this->request('POST', '/api/activity/play', ['songId' => $played]));
                $this->subscribing->service(TransactionPortInterface::class)->run(function () use ($library, $root): void {
                    $files = $this->subscribing->service(LibraryMediaFilesInterface::class);
                    self::assertFalse($files->isHeldByDeleteForImport($library));
                    self::assertSame(["{$root}/kept.flac"], array_keys($files->lockAvailableHashesByPathsForImport($library, ["{$root}/kept.flac"])));
                    $this->song(connection: $this->subscribing->connection());
                });
            } catch (\Throwable $failure) {
                throw $this->failure ??= $failure;
            }
        });

        $this->worker->service(MusicScanner::class)->scan($scanned, lease: new LibraryScanLease($libraries, new NativeClock(), $scanned, $claim, 900, 60));

        self::assertSame(700, $this->observer()->fetchOne('SELECT count(*) FROM library_file_index WHERE library_id = ? AND NOT available', [$library->toString()]));
    }

    private function readFeed(): void
    {
        $this->publisher->answers[FollowedPodcast::FEED] = PodcastPublisher::feed('Havnesnak', FollowedPodcast::episodes(200));

        $this->podcast->read($this->worker);

        self::assertSame(200, $this->podcast->count());
    }

    /** @return string the public ID of a song that nobody has played */
    private function song(?string $path = null, ?Connection $connection = null): string
    {
        $connection ??= $this->observer();
        $public = new PublicId()->toString();
        $song = Uuid::v7()->toString();
        $connection->executeStatement(
            "INSERT INTO songs (id, public_id, album_id, title, path, size, mime_type, created_at, updated_at) VALUES (?, ?, ?, 'Glemmer du', ?, 1, 'audio/flac', now(), now())",
            [$song, $public, $this->own['album'][0], $path ?? "{$this->folder}/{$public}.flac"],
        );
        $connection->executeStatement(
            "INSERT INTO artist_song (id, artist_id, song_id, role, credited_name) VALUES (gen_random_uuid(), ?, ?, 'primary', 'Kai Normann Andersen')",
            [$this->own['artist'][0], $song],
        );

        return $public;
    }

    /** @return array<string, array{string, string}> */
    private function music(): array
    {
        $slug = 'music-' . bin2hex(random_bytes(6));
        $library = [Uuid::v7()->toString(), new PublicId()->toString()];
        $this->observer()->executeStatement(
            "INSERT INTO libraries (id, public_id, name, slug, path, type, sort_order, created_at, updated_at) VALUES (?, ?, ?, ?, ?, 'music', 0, now(), now())",
            [...$library, $slug, $slug, "{$this->folder}/{$slug}"],
        );
        $artist = [ArtistSyncRace::insertArtist($this->observer(), 'Kai Normann Andersen', self::MUSICIAN)];
        $artist[] = $this->observer()->fetchOne('SELECT public_id FROM artists WHERE id = ?', [$artist[0]]);
        $album = [Uuid::v7()->toString(), new PublicId()->toString()];
        $this->observer()->executeStatement("INSERT INTO albums (id, public_id, library_id, title, type, created_at, updated_at) VALUES (?, ?, ?, 'Filmmelodier', 'album', now(), now())", [...$album, $library[0]]);
        $this->observer()->executeStatement("INSERT INTO artist_album (id, artist_id, album_id, role, credited_name) VALUES (gen_random_uuid(), ?, ?, 'primary', 'Kai Normann Andersen')", [$artist[0], $album[0]]);

        return ['music' => $library, 'artist' => $artist, 'album' => $album];
    }

    private function jobKernel(): JobKernel
    {
        $kernel = JobKernel::start(self::$raceDirectory . '/jobs', [
            ...SeriesOnDisk::SERVICES, VideoMatchRefreshStoreInterface::class, VideoRepositoryInterface::class, LibraryMediaFilesInterface::class,
            TransactionPortInterface::class, TvLibraryIngest::class, ArtistPortInterface::class, MatchComparisonBuilder::class, PersonArtistLinkPortInterface::class,
            MessageBusInterface::class, DbalIntroAnalysisRuns::class, DiscBackupObservationPortInterface::class, LibraryRepositoryInterface::class, MusicScanner::class,
            ApplyMatchHandler::class, MatchSnapshots::class, CandidateScorer::class,
        ]);
        $kernel->getContainer()->set(PublicDownload::class, $this->publisher->download());

        return $kernel;
    }
}
