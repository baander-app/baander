<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Activity\Application\Command\ReportEpisodeCreditsCommand;
use App\Catalog\Domain\Model\TvEpisode;
use App\Catalog\Domain\Model\TvSeason;
use App\Catalog\Domain\Model\TvSeries;
use App\Catalog\Domain\Model\Video;
use App\Catalog\Domain\Model\VideoPlacement;
use App\Catalog\Infrastructure\Doctrine\Repository\TvCatalogRepository;
use App\Catalog\Infrastructure\Doctrine\Repository\VideoRepository;
use App\Library\Infrastructure\Doctrine\Entity\LibraryEntity;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Shared\Infrastructure\Doctrine\Platform\BaanderDriverMiddleware;
use App\Shared\Infrastructure\Doctrine\Type\CustomTypesRegistrar;
use App\Tests\Fixtures\Activity\EpisodeCreditsRace;
use App\Tests\Fixtures\Catalog\ArtistImportIdentityRace;
use App\Tests\Fixtures\Party\PartyDeletionRace;
use App\Tests\Fixtures\Shared\BlockedLockWait;
use App\Tests\Support\FinalSchemaBootstrap;
use App\Tests\Support\LockOrder\RecordedConnection;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\ORM\EntityManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * Members who watch an episode together are each credited at its credits through a report of
 * their own, which the production handler applies over a disposable schema of the migrated
 * tables. The series has three episodes, one file each, whose credits start at 88% of the file;
 * the two members who watch together were 870 seconds into the first when its credits came.
 *
 * Each race test holds one transaction open in the test process, the report's at a pause before a
 * chosen statement or an account deletion's before its commit, starts the other side in a child
 * process, and lets the transaction go on once the child waits on it.
 */
final class EpisodeCreditsReportTest extends TestCase
{
    private const string REPORTED_AT = '2026-12-17 20:00:00+00';

    /** The report's seeding of the next episode's position, after it cleared the finished one. */
    private const string NEXT_EPISODE_SEED = '/\borigin_placement_id, origin_episode_id, origin_movie_id\)/';

    private Connection $observer;
    private Connection $reporter;
    private int $reporterPid;
    private EntityManager $manager;
    private MockClock $clock;
    private string $schema;
    private Uuid $library;

    /** @var list<TvEpisode> */
    private array $episodes = [];

    /** @var list<Video> */
    private array $videos = [];

    /** @var list<VideoPlacement> */
    private array $placements = [];

    /** @var array{id: Uuid, email: string} */
    private array $first;

    /** @var array{id: Uuid, email: string} */
    private array $second;

    /** @var array<string, \Closure(): void> what runs before the first statement each pattern matches */
    private array $pauses = [];

    /** @var list<array{process: resource, output: resource, application: string}> */
    private array $children = [];

    protected function setUp(): void
    {
        if (!getenv('OUTBOX_TEST_DATABASE_URL')) {
            self::markTestSkipped('Set OUTBOX_TEST_DATABASE_URL to a disposable PostgreSQL database.');
        }

        $this->schema = 'episode_credits_' . (random_bytes(8) |> bin2hex(...));
        $this->observer = ArtistImportIdentityRace::connect('public');
        self::assertStringStartsWith('18.', (string) $this->observer->fetchOne('SHOW server_version'));
        // A locking read that waited sees the other session's commit only under READ COMMITTED.
        self::assertSame('read committed', $this->observer->fetchOne('SHOW default_transaction_isolation'));
        $this->observer->executeStatement('CREATE SCHEMA ' . $this->schema);
        $this->observer->executeStatement('SET search_path TO ' . $this->schema . ', public');
        FinalSchemaBootstrap::bootstrap($this->observer);

        $this->reporter = $this->pausingConnection();
        $this->reporterPid = (int) $this->reporter->fetchOne('SELECT pg_backend_pid()');
        $this->manager = ArtistImportIdentityRace::entityManager($this->reporter);
        $this->clock = new MockClock('2026-12-17 20:00:05+00');
        $this->seedSeries();
        $this->first = $this->member();
        $this->second = $this->member();
        foreach ([$this->first, $this->second] as $member) {
            $this->watching($member['id']);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->children as $child) {
            if (is_resource($child['process']) && proc_get_status($child['process'])['running']) {
                proc_terminate($child['process'], 9);
            }
        }
        if (isset($this->reporter)) {
            while ($this->reporter->isTransactionActive()) {
                $this->reporter->rollBack();
            }
            $this->reporter->close();
        }
        if (isset($this->observer)) {
            $this->observer->executeStatement('DROP SCHEMA IF EXISTS ' . $this->schema . ' CASCADE');
            $this->observer->close();
        }
    }

    public function testTwoMembersWhoReachTheCreditsTogetherAreEachMarkedWatchedAndBothUpNextRowsAdvance(): void
    {
        foreach ([$this->first, $this->second] as $member) {
            self::assertSame([], $this->upNext($member['id']), 'Nothing is up next while the first episode plays.');
        }

        foreach ([$this->first, $this->second] as $member) {
            self::assertSame(['credited' => true], $this->report($member['id'], 885.0));
        }

        foreach ([$this->first, $this->second] as $member) {
            self::assertSame([$this->episodes[0]->getId()->toString()], $this->watchedEpisodes($member['id']));
            self::assertSame(
                [
                    $this->videos[0]->getId()->toString() => [null, $this->episodes[0]->getId()->toString()],
                    $this->videos[1]->getId()->toString() => [0.0, $this->episodes[1]->getId()->toString()],
                ],
                $this->positions($member['id']),
                'The first episode\'s position is cleared and the second starts from the beginning.',
            );
            self::assertSame($this->episodes[0]->getId()->toString(), $this->completedEpisode($member['id']));
            self::assertSame([$this->episodes[1]->getPublicId()->toString()], $this->upNext($member['id']));
        }
    }

    public function testAReportBeforeTheCreditsIsRefusedAndChangesNothing(): void
    {
        $before = $this->rowsOf($this->second['id']);

        self::assertSame(['conflict' => 'The playback position has not reached the credits.'], $this->report($this->second['id'], 850.0));

        self::assertSame($before, $this->rowsOf($this->second['id']));
    }

    public function testAReportForAMemberWhoCannotSeeTheSeriesIsRefused(): void
    {
        $outsider = $this->member();

        self::assertSame(['not_found' => 'The episode is unavailable.'], $this->report($outsider['id'], 885.0));

        self::assertSame(
            ['users' => [[$outsider['id']->toString()]], 'resume_positions' => [], 'watched_marks' => [], 'series_viewing_progress' => []],
            $this->rowsOf($outsider['id']),
        );
    }

    public function testTheSameReportSentTwiceChangesNothingTheSecondTime(): void
    {
        self::assertSame(['credited' => true], $this->report($this->second['id'], 885.0));
        $credited = $this->rowsOf($this->second['id']);
        $this->clock->sleep(30);

        self::assertSame(['credited' => true], $this->report($this->second['id'], 885.0));

        self::assertSame($credited, $this->rowsOf($this->second['id']));
    }

    /**
     * The second member's report has cleared the first episode's position and holds that row
     * when their account's deletion starts. The deletion waits for the report, which seeds the
     * next episode, commits, and the deletion then removes everything of that member's.
     */
    public function testAnAccountDeletionWaitsForTheMembersReportAndBothComplete(): void
    {
        self::assertSame(['credited' => true], $this->report($this->first['id'], 885.0));
        $heldAtPause = null;
        $this->pauses[self::NEXT_EPISODE_SEED] = function () use (&$heldAtPause): void {
            $heldAtPause = $this->isRowHeld($this->second['id']);
            $deletion = PartyDeletionRace::start($this->schema, 'delete', $this->second['email']);
            $this->children[] = $deletion;
            BlockedLockWait::await($this->observer, $deletion, $this->reporterPid);
        };

        $reported = $this->report($this->second['id'], 885.0);

        self::assertSame([], array_keys($this->pauses), 'The report reached the seeding of the next episode.');
        $deleted = ArtistImportIdentityRace::finish(array_shift($this->children), $this->observer);
        self::assertSame(['report' => ['credited' => true], 'deletion' => ['done' => true]], ['report' => $reported, 'deletion' => $deleted]);
        self::assertTrue($heldAtPause, 'The report holds the member\'s row before it writes their viewing rows.');
        self::assertSame(
            ['users' => [], 'resume_positions' => [], 'watched_marks' => [], 'series_viewing_progress' => []],
            $this->rowsOf($this->second['id']),
        );
        self::assertSame([$this->episodes[0]->getId()->toString()], $this->watchedEpisodes($this->first['id']));
    }

    /**
     * The test session has deleted the second member's account and not committed. Their report
     * waits on that deletion before it reads or writes anything, and once the deletion commits it
     * answers that the member is gone.
     */
    public function testAReportThatWaitsForTheDeletionOfItsMembersAccountIsRefusedOnceTheDeletionCommits(): void
    {
        $this->reporter->beginTransaction();
        self::assertSame(1, $this->reporter->executeStatement('DELETE FROM users WHERE id = ?', [$this->second['id']->toString()]));

        $report = EpisodeCreditsRace::start(
            $this->schema,
            $this->library,
            $this->second['id'],
            $this->videos[0]->getPublicId(),
            $this->episodes[0]->getPublicId(),
            885.0,
            self::REPORTED_AT,
        );
        $this->children[] = $report;
        $waiting = BlockedLockWait::await($this->observer, $report, $this->reporterPid);
        $waitedIn = (string) $this->observer->fetchOne('SELECT query FROM pg_stat_activity WHERE pid = ?', [$waiting['pid']]);
        $this->reporter->commit();
        $reported = ArtistImportIdentityRace::finish(array_shift($this->children), $this->observer);

        self::assertSame(['not_found' => 'The member no longer exists.'], $reported);
        self::assertStringStartsWith('SELECT 1 FROM users', $waitedIn, 'The report waits for the deletion at the member\'s row, before any viewing row.');
        self::assertSame(
            ['users' => [], 'resume_positions' => [], 'watched_marks' => [], 'series_viewing_progress' => []],
            $this->rowsOf($this->second['id']),
        );
    }

    /** @return array<string, string|true> */
    private function report(Uuid $member, float $position): array
    {
        $handler = EpisodeCreditsRace::handler($this->manager, $this->library, [$this->first['id'], $this->second['id']], $this->clock);

        return EpisodeCreditsRace::outcome($handler, new ReportEpisodeCreditsCommand(
            $member,
            $this->videos[0]->getPublicId(),
            $this->episodes[0]->getPublicId(),
            $position,
            new \DateTimeImmutable(self::REPORTED_AT),
        ));
    }

    /** @return list<string> the public IDs of the member's Up Next episodes */
    private function upNext(Uuid $member): array
    {
        $rows = EpisodeCreditsRace::viewing($this->manager, $this->library, $this->clock)
            ->upNext($member, LibraryReadScope::restricted([$this->library]))['items'];

        return array_column($rows, 'titleId');
    }

    /** One series of three episodes, one file each, in one library. */
    private function seedSeries(): void
    {
        $library = new LibraryEntity('Shows', 'shows', '/media/baander.app/shows', 'tv_show', 'local');
        $this->manager->persist($library);
        $this->manager->flush();
        $this->library = $library->getId();
        $catalog = new TvCatalogRepository($this->manager);
        $videos = new VideoRepository($this->manager);
        $series = TvSeries::create($this->library, '/media/baander.app/shows/credits', 'Credits');
        $catalog->saveSeries($series);
        $catalog->flush();
        $season = TvSeason::create($series->getId(), 1);
        $catalog->saveSeason($season);
        $catalog->flush();
        for ($number = 1; $number <= 3; ++$number) {
            $episode = TvEpisode::create($series->getId(), $season->getId(), $number, 'Episode ' . $number);
            $catalog->saveEpisode($episode);
            $catalog->flush();
            $video = Video::create('/media/baander.app/shows/credits/e' . $number . '.mkv', 'credits-e' . $number, duration: EpisodeCreditsRace::DURATION_SECONDS);
            $videos->save($video);
            $placement = VideoPlacement::create($this->library, $video->getId(), 'credits/e' . $number . '.mkv', [], seriesId: $series->getId());
            $placement->assignEpisodes([$episode->getId()]);
            $catalog->savePlacement($placement);
            $catalog->flush();
            $this->episodes[] = $episode;
            $this->videos[] = $video;
            $this->placements[] = $placement;
        }
    }

    /**
     * A committed account, as a sign-up stores it.
     *
     * @return array{id: Uuid, email: string}
     */
    private function member(): array
    {
        $id = new Uuid();
        $email = 'viewer-' . $id . '@baander.app';
        $this->observer->executeStatement(
            "INSERT INTO users (id, public_id, name, email, password, created_at, updated_at) VALUES (?, ?, 'Viewer', ?, 'test-only', now(), now())",
            [$id->toString(), new PublicId()->toString(), $email],
        );

        return ['id' => $id, 'email' => $email];
    }

    /** The member's progress reports have stored their position in the first episode and its series' last play. */
    private function watching(Uuid $member): void
    {
        $this->observer->insert('resume_positions', [
            'id' => Uuid::v7()->toString(),
            'user_id' => $member->toString(),
            'video_id' => $this->videos[0]->getId()->toString(),
            'origin_placement_id' => $this->placements[0]->getId()->toString(),
            'origin_episode_id' => $this->episodes[0]->getId()->toString(),
            'position_seconds' => 870.0,
            'reported_at' => '2026-12-17 19:59:50+00',
            'last_played_at' => '2026-12-17 19:59:50+00',
        ]);
        $this->observer->insert('series_viewing_progress', [
            'id' => Uuid::v7()->toString(),
            'user_id' => $member->toString(),
            'series_id' => $this->episodes[0]->getSeriesId()->toString(),
            'last_played_at' => '2026-12-17 19:59:50+00',
        ]);
    }

    /** @return list<string> the IDs of the episodes the member has marked watched */
    private function watchedEpisodes(Uuid $member): array
    {
        return array_map(strval(...), $this->observer->fetchFirstColumn(
            'SELECT episode_id FROM watched_marks WHERE user_id = ? ORDER BY episode_id',
            [$member->toString()],
        ));
    }

    /** @return array<string, array{?float, ?string}> each of the member's video positions and the episode it resumes, by video */
    private function positions(Uuid $member): array
    {
        $positions = [];
        foreach ($this->observer->fetchAllNumeric(
            'SELECT video_id, position_seconds, origin_episode_id FROM resume_positions WHERE user_id = ? ORDER BY video_id',
            [$member->toString()],
        ) as [$video, $position, $episode]) {
            $positions[(string) $video] = [$position === null ? null : (float) $position, $episode === null ? null : (string) $episode];
        }

        return $positions;
    }

    private function completedEpisode(Uuid $member): ?string
    {
        $episode = $this->observer->fetchOne('SELECT completed_episode_id FROM series_viewing_progress WHERE user_id = ?', [$member->toString()]);

        return $episode === false || $episode === null ? null : (string) $episode;
    }

    /** @return array<string, list<list<mixed>>> the member's account and every viewing row of theirs, all columns */
    private function rowsOf(Uuid $member): array
    {
        $rows = ['users' => $this->observer->fetchAllNumeric('SELECT id FROM users WHERE id = ?', [$member->toString()])];
        foreach (['resume_positions' => 'video_id', 'watched_marks' => 'episode_id', 'series_viewing_progress' => 'series_id'] as $table => $order) {
            $rows[$table] = $this->observer->fetchAllNumeric("SELECT * FROM {$table} WHERE user_id = ? ORDER BY {$order}", [$member->toString()]);
        }

        return $rows;
    }

    /** Whether another session holds the member's row in a mode that blocks its DELETE. */
    private function isRowHeld(Uuid $member): bool
    {
        try {
            $this->observer->executeQuery('SELECT 1 FROM users WHERE id = ? FOR UPDATE NOWAIT', [$member->toString()])->free();
        } catch (DriverException $refused) {
            if ($refused->getSQLState() === '55P03') {
                return true;
            }
            throw $refused;
        }

        return false;
    }

    /**
     * A connection to the test's schema that runs the pause registered for the first statement
     * matching its pattern before it sends that statement.
     */
    private function pausingConnection(): Connection
    {
        CustomTypesRegistrar::register();
        $configuration = new Configuration();
        $configuration->setMiddlewares([new BaanderDriverMiddleware(), self::statementObserver($this->reached(...))]);
        $connection = RecordedConnection::open(
            new DsnParser(['postgresql' => 'pdo_pgsql'])->parse((string) getenv('OUTBOX_TEST_DATABASE_URL')),
            $configuration,
        );
        $connection->executeStatement('SET search_path TO ' . $this->schema . ', public');
        // Bounds a wait no deadlock check ends; the report then fails on the timeout.
        $connection->executeStatement("SET lock_timeout = '10s'");

        return $connection;
    }

    private function reached(string $sql): void
    {
        foreach ($this->pauses as $pattern => $pause) {
            if (preg_match($pattern, $sql) === 1) {
                unset($this->pauses[$pattern]);
                $pause();
            }
        }
    }

    /** @param \Closure(string): void $reached called with each statement before the driver prepares or runs it */
    private static function statementObserver(\Closure $reached): Middleware
    {
        return new readonly class ($reached) implements Middleware {
            /** @param \Closure(string): void $reached */
            public function __construct(private \Closure $reached)
            {
            }

            public function wrap(Driver $driver): Driver
            {
                return new class ($driver, $this->reached) extends AbstractDriverMiddleware {
                    /** @param \Closure(string): void $reached */
                    public function __construct(Driver $driver, private readonly \Closure $reached)
                    {
                        parent::__construct($driver);
                    }

                    public function connect(#[\SensitiveParameter] array $params): DriverConnection
                    {
                        return new class (parent::connect($params), $this->reached) extends AbstractConnectionMiddleware {
                            /** @param \Closure(string): void $reached */
                            public function __construct(DriverConnection $connection, private readonly \Closure $reached)
                            {
                                parent::__construct($connection);
                            }

                            public function prepare(string $sql): Statement
                            {
                                ($this->reached)($sql);

                                return parent::prepare($sql);
                            }

                            public function query(string $sql): Result
                            {
                                ($this->reached)($sql);

                                return parent::query($sql);
                            }

                            public function exec(string $sql): int|string
                            {
                                ($this->reached)($sql);

                                return parent::exec($sql);
                            }
                        };
                    }
                };
            }
        };
    }
}
