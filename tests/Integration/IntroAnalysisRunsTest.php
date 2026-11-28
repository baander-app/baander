<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Catalog\Application\Port\IntroDecisionStoreInterface;
use App\Catalog\Infrastructure\Doctrine\DbalIntroAnalysisRuns;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Catalog\ArtistImportIdentityRace;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20261128220000;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use App\Catalog\Application\Intro\IntroAnalysisCapacityExceeded;
use Doctrine\DBAL\ParameterType;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Catalog\Application\Intro\IntroAnalysisScratchMissing;
use App\Catalog\Application\Intro\AudioFingerprint;
use App\Catalog\Application\Intro\IntroAudioExtractorInterface;
use App\Catalog\Application\Intro\IntroDetector;
use App\Catalog\Infrastructure\Doctrine\Repository\IntroDecisionStore;
use App\Library\Infrastructure\Doctrine\Repository\LibraryFileIndexRepository;
use App\Library\Infrastructure\LibraryFileAvailability;
use App\Shared\Domain\Model\PublicId;
use Symfony\Component\Process\Process;
use DoctrineMigrations\Version20261128170000;

final class IntroAnalysisRunsTest extends TestCase
{
    private Connection $connection;
    private Connection $observer;
    private string $schema;
    private Uuid $library;
    private Uuid $season;
    private DbalIntroAnalysisRuns $runs;

    protected function setUp(): void
    {
        if (!getenv('OUTBOX_TEST_DATABASE_URL')) {
            self::markTestSkipped('Set OUTBOX_TEST_DATABASE_URL to disposable PostgreSQL.');
        }
        $this->connection = ArtistImportIdentityRace::connect('public');
        $this->schema = 'intro_runs_' . bin2hex(random_bytes(6));
        $this->connection->executeStatement('CREATE SCHEMA ' . $this->schema);
        $this->connection->executeStatement('SET search_path TO ' . $this->schema . ', public');
        foreach ([
            'libraries' => 'id uuid PRIMARY KEY, path text, intro_analysis_enabled boolean NOT NULL DEFAULT false',
            'tv_series' => 'id uuid PRIMARY KEY, library_id uuid',
            'tv_seasons' => 'id uuid PRIMARY KEY, public_id text DEFAULT substr(md5(random()::text), 1, 21), series_id uuid',
            'tv_episodes' => 'id uuid PRIMARY KEY, season_id uuid, series_id uuid',
            'videos' => 'id uuid PRIMARY KEY, hash text, probe jsonb',
            'video_placements' => 'id uuid PRIMARY KEY, public_id text DEFAULT substr(md5(random()::text), 1, 21), library_id uuid, series_id uuid, video_id uuid, relative_path text',
            'video_placement_episode' => 'id uuid PRIMARY KEY, episode_id uuid, placement_id uuid',
            'library_file_index' => 'id uuid PRIMARY KEY, library_id uuid, path text, hash text, available boolean',
            'scheduled_jobs' => 'id uuid, public_id text, revision uuid, name text, expression text, job_type text, command text, status text, description text, parameters jsonb, created_at timestamptz, updated_at timestamptz, next_run_at timestamptz, recovery_after timestamptz, run_count int',
        ] as $name => $columns) {
            $this->connection->executeStatement('CREATE TABLE ' . $name . ' (' . $columns . ')');
        }
        $this->connection->executeStatement('CREATE TABLE captured_job_inserts (id uuid)');
        $this->connection->executeStatement(<<<'SQL'
            CREATE FUNCTION capture_job_insert() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                INSERT INTO captured_job_inserts (id) VALUES (NEW.id);
                RETURN NULL;
            END $$
            SQL);
        $this->connection->executeStatement('CREATE TRIGGER query_capture_insert AFTER INSERT ON scheduled_jobs FOR EACH ROW EXECUTE FUNCTION capture_job_insert()');
        require_once dirname(__DIR__, 2) . '/migrations/Version20261128220000.php';
        $migration = new Version20261128220000($this->connection, new NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $query) {
            $this->connection->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
        }
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM captured_job_inserts'));
        self::assertSame('O', $this->connection->fetchOne("SELECT tgenabled FROM pg_trigger WHERE tgrelid = 'scheduled_jobs'::regclass AND tgname = 'query_capture_insert'"));
        $this->library = Uuid::v7();
        $this->season = Uuid::v7();
        $series = Uuid::v7();
        $this->connection->insert('libraries', ['id' => $this->library->toString(), 'path' => '/media/tv', 'intro_analysis_enabled' => 'true']);
        $this->connection->insert('tv_series', ['id' => $series->toString(), 'library_id' => $this->library->toString()]);
        $this->connection->insert('tv_seasons', ['id' => $this->season->toString(), 'series_id' => $series->toString()]);
        $this->observer = ArtistImportIdentityRace::connect($this->schema);
        $this->runs = new DbalIntroAnalysisRuns($this->connection, $this->createStub(IntroDecisionStoreInterface::class));
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) {
            if (isset($this->observer)) {
                $this->observer->close();
            }
            $this->connection->executeStatement('DROP SCHEMA ' . $this->schema . ' CASCADE');
            $this->connection->close();
        }
    }

    public function testDuplicateDeliveryCoalescesAndCheckpointResumes(): void
    {
        $claim = $this->runs->claim();
        self::assertNotNull($claim);
        $other = new DbalIntroAnalysisRuns($this->observer, $this->createStub(IntroDecisionStoreInterface::class));
        self::assertNull($other->claim());
        self::assertTrue($this->runs->finish($claim, ['source' => 2], false, []));
        $resumed = $other->claim();
        self::assertNotNull($resumed);
        self::assertSame(['source' => 2], $resumed['state']);
        self::assertNotSame($claim['token'], $resumed['token']);
        self::assertFalse($this->runs->finish($claim, [], true, []));
    }

    public function testRerunFencesPreviousWorkerAndKeepsPendingWork(): void
    {
        $claim = $this->runs->claim();
        self::assertNotNull($claim);
        $other = new DbalIntroAnalysisRuns($this->observer, $this->createStub(IntroDecisionStoreInterface::class));
        $other->requestSeason($this->library, $this->season);
        self::assertFalse($this->runs->current($claim));
        self::assertFalse($this->runs->finish($claim, [], true, []));
        $this->runs->release($claim);
        $this->connection->executeStatement("UPDATE catalog_intro_runs SET due_at = clock_timestamp() - interval '1 second'");
        $next = $other->claim();
        self::assertNotNull($next);
        self::assertGreaterThan($claim['generation'], $next['generation']);
        self::assertSame([], $next['state']);
    }

    public function testDisableThenImmediateEnableFencesAClaim(): void
    {
        $claim = $this->runs->claim();
        self::assertNotNull($claim);
        $this->observer->executeStatement('UPDATE libraries SET intro_analysis_enabled = false');
        self::assertSame($claim['generation'] + 1, (int) $this->connection->fetchOne('SELECT requested_generation FROM catalog_intro_runs'));
        $this->observer->executeStatement('UPDATE libraries SET intro_analysis_enabled = true');
        self::assertSame($claim['generation'] + 2, (int) $this->connection->fetchOne('SELECT requested_generation FROM catalog_intro_runs'));
        self::assertFalse($this->runs->current($claim));
        self::assertFalse($this->runs->finish($claim, [], true, []));
    }

    public function testExpiredLeaseCanBeRecoveredWithoutOldPublication(): void
    {
        $claim = $this->runs->claim();
        self::assertNotNull($claim);
        $this->connection->executeStatement("UPDATE catalog_intro_runs SET lease_until = clock_timestamp() - interval '1 second'");
        $next = $this->runs->claim();
        self::assertNotNull($next);
        self::assertFalse($this->runs->current($claim));
        self::assertTrue($this->runs->finish($next, [], true, []));
        self::assertFalse($this->runs->pending());
    }
    public function testFileAvailabilityChangesDirtyOnlyTheAffectedSeason(): void
    {
        $series = $this->connection->fetchOne('SELECT id FROM tv_series');
        $episode = Uuid::v7()->toString();
        $video = Uuid::v7()->toString();
        $placement = Uuid::v7()->toString();
        $index = Uuid::v7()->toString();
        $this->connection->insert('tv_episodes', ['id' => $episode, 'season_id' => $this->season->toString(), 'series_id' => $series]);
        $this->connection->insert('videos', ['id' => $video, 'hash' => 'first-hash']);
        $this->connection->insert('video_placements', ['id' => $placement, 'library_id' => $this->library->toString(), 'series_id' => $series, 'video_id' => $video, 'relative_path' => 'episode.mkv']);
        $this->connection->insert('video_placement_episode', ['id' => Uuid::v7()->toString(), 'episode_id' => $episode, 'placement_id' => $placement]);
        $this->connection->insert('library_file_index', ['id' => $index, 'library_id' => $this->library->toString(), 'path' => '/media/tv/episode.mkv', 'hash' => 'first-hash', 'available' => 'true']);
        $claim = $this->runs->claim();
        self::assertNotNull($claim);
        $this->observer->executeStatement('UPDATE video_placements SET relative_path = relative_path WHERE id = ?', [$placement]);
        self::assertTrue($this->runs->current($claim));
        $this->observer->executeStatement('UPDATE library_file_index SET available = true WHERE id = ?', [$index]);
        self::assertTrue($this->runs->current($claim));
        $this->observer->executeStatement('UPDATE library_file_index SET available = false WHERE id = ?', [$index]);
        self::assertFalse($this->runs->current($claim));
    }

    public function testEpisodeMoveDirtiesBothSeasons(): void
    {
        $series = $this->connection->fetchOne('SELECT id FROM tv_series');
        $otherSeason = Uuid::v7()->toString();
        $episode = Uuid::v7()->toString();
        $this->connection->insert('tv_seasons', ['id' => $otherSeason, 'series_id' => $series]);
        $this->connection->insert('tv_episodes', ['id' => $episode, 'season_id' => $this->season->toString(), 'series_id' => $series]);
        $before = $this->connection->fetchAllKeyValue('SELECT season_id, requested_generation FROM catalog_intro_runs');
        $this->observer->executeStatement('UPDATE tv_episodes SET season_id = ? WHERE id = ?', [$otherSeason, $episode]);
        $after = $this->connection->fetchAllKeyValue('SELECT season_id, requested_generation FROM catalog_intro_runs');
        self::assertSame((int) $before[$this->season->toString()] + 1, (int) $after[$this->season->toString()]);
        self::assertSame((int) $before[$otherSeason] + 1, (int) $after[$otherSeason]);
    }

    public function testProbeRefreshDirtiesItsSeasonButUnrelatedVideoDoesNot(): void
    {
        $series = $this->connection->fetchOne('SELECT id FROM tv_series');
        $episode = Uuid::v7()->toString();
        $video = Uuid::v7()->toString();
        $placement = Uuid::v7()->toString();
        $this->connection->insert('tv_episodes', ['id' => $episode, 'season_id' => $this->season->toString(), 'series_id' => $series]);
        $this->connection->insert('videos', ['id' => $video, 'hash' => 'source-hash']);
        $this->connection->insert('video_placements', ['id' => $placement, 'library_id' => $this->library->toString(), 'series_id' => $series, 'video_id' => $video, 'relative_path' => 'episode.mkv']);
        $this->connection->insert('video_placement_episode', ['id' => Uuid::v7()->toString(), 'episode_id' => $episode, 'placement_id' => $placement]);
        $unrelated = Uuid::v7()->toString();
        $this->connection->insert('videos', ['id' => $unrelated, 'hash' => 'other-hash']);
        $claim = $this->runs->claim();
        self::assertNotNull($claim);
        $this->observer->executeStatement("UPDATE videos SET probe = '{\"duration\":300}' WHERE id = ?", [$unrelated]);
        self::assertTrue($this->runs->current($claim));
        $this->observer->executeStatement("UPDATE videos SET probe = '{\"duration\":300}' WHERE id = ?", [$video]);
        self::assertFalse($this->runs->current($claim));
    }

    public function testLibraryRelocationFencesTheOldSourcePaths(): void
    {
        $claim = $this->runs->claim();
        self::assertNotNull($claim);
        $this->observer->executeStatement("UPDATE libraries SET path = '/media/moved-tv'");
        self::assertFalse($this->runs->current($claim));
    }

    public function testAddingAnotherSeasonToAFileDirtiesBothExistingAndNewOwners(): void
    {
        $series = $this->connection->fetchOne('SELECT id FROM tv_series');
        $otherSeason = Uuid::v7()->toString();
        $first = Uuid::v7()->toString();
        $second = Uuid::v7()->toString();
        $video = Uuid::v7()->toString();
        $placement = Uuid::v7()->toString();
        $this->connection->insert('tv_seasons', ['id' => $otherSeason, 'series_id' => $series]);
        $this->connection->insert('tv_episodes', ['id' => $first, 'season_id' => $this->season->toString(), 'series_id' => $series]);
        $this->connection->insert('tv_episodes', ['id' => $second, 'season_id' => $otherSeason, 'series_id' => $series]);
        $this->connection->insert('videos', ['id' => $video, 'hash' => 'shared']);
        $this->connection->insert('video_placements', ['id' => $placement, 'library_id' => $this->library->toString(), 'series_id' => $series, 'video_id' => $video, 'relative_path' => 'shared.mkv']);
        $this->connection->insert('video_placement_episode', ['id' => Uuid::v7()->toString(), 'episode_id' => $first, 'placement_id' => $placement]);
        $before = $this->connection->fetchAllKeyValue('SELECT season_id, requested_generation FROM catalog_intro_runs');
        $this->observer->insert('video_placement_episode', ['id' => Uuid::v7()->toString(), 'episode_id' => $second, 'placement_id' => $placement]);
        $after = $this->connection->fetchAllKeyValue('SELECT season_id, requested_generation FROM catalog_intro_runs');
        self::assertSame((int) $before[$this->season->toString()] + 1, (int) $after[$this->season->toString()]);
        self::assertSame((int) $before[$otherSeason] + 1, (int) $after[$otherSeason]);
    }

    public function testFingerprintWindowsAreBinaryDeduplicatedAndRemovedAfterCompletion(): void
    {
        $claim = $this->runs->claim();
        self::assertNotNull($claim);
        $words = array_fill(0, 1500, 0xffffffff);
        $key = hash('sha256', 'shared-file-window');
        $window = ['source' => 0, 'offset' => 0, 'step' => 123.0, 'context' => 2000.0, 'version' => 'test', 'key' => $key, 'words' => $words];
        self::assertTrue($this->runs->finish($claim, ['windows' => [$window]], false, []));
        self::assertSame(6000, (int) $this->connection->fetchOne('SELECT scratch_bytes FROM catalog_intro_runs'));
        $resumed = $this->runs->claim();
        self::assertNotNull($resumed);
        self::assertArrayNotHasKey('words', $resumed['state']['windows'][0]);
        self::assertSame($words, $this->runs->loadWindow($resumed, $key));
        $rowVersion = $this->connection->fetchOne('SELECT xmin::text FROM catalog_intro_windows');
        $resumed['state']['windows'][] = [...$window, 'source' => 1];
        self::assertTrue($this->runs->finish($resumed, $resumed['state'], false, []));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT count(*) FROM catalog_intro_windows'));
        self::assertSame($rowVersion, $this->connection->fetchOne('SELECT xmin::text FROM catalog_intro_windows'));
        self::assertSame(6000, (int) $this->connection->fetchOne('SELECT scratch_bytes FROM catalog_intro_runs'));
        $last = $this->runs->claim();
        self::assertNotNull($last);
        self::assertTrue($this->runs->finish($last, $last['state'], true, []));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM catalog_intro_windows'));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT scratch_bytes FROM catalog_intro_runs'));
    }

    #[DataProvider('seasonSizes')]
    public function testFullLengthSeasonRetainsSmallCursorWithoutRewritingRawWindows(int $episodeCount): void
    {
        $claim = $this->runs->claim();
        self::assertNotNull($claim);
        // Forty-three overlapping windows cover each 45-minute file with 3-minute windows and a 1-minute step.
        $windowCount = $episodeCount * 43;
        $bytes = str_repeat("\xff", 6000);
        $this->connection->executeStatement(<<<'SQL'
INSERT INTO catalog_intro_windows (library_id, season_id, generation, window_key, words)
SELECT :library, :season, :generation, lpad(to_hex(number), 64, '0'), :words
FROM generate_series(0, CAST(:last AS integer)) number
SQL, ['library' => $claim['library'], 'season' => $claim['season'], 'generation' => $claim['generation'], 'words' => $bytes, 'last' => $windowCount - 1], ['words' => ParameterType::BINARY]);
        $this->connection->executeStatement('UPDATE catalog_intro_runs SET scratch_bytes = ?', [$windowCount * 6000]);
        $windows = [];
        for ($index = 0; $index < $windowCount; ++$index) {
            $windows[] = ['source' => intdiv($index, 43), 'offset' => ($index % 43) * 60000, 'step' => 123.0, 'context' => 2000.0, 'version' => 'test', 'anchors' => base64_encode(str_repeat('a', 256)), 'key' => str_pad(dechex($index), 64, '0', STR_PAD_LEFT)];
        }
        $versionBefore = $this->connection->fetchOne('SELECT min(xmin::text) FROM catalog_intro_windows');
        self::assertTrue($this->runs->finish($claim, ['windows' => $windows, 'left' => 0, 'right' => 1], false, []));
        self::assertLessThan($episodeCount * 25000, (int) $this->connection->fetchOne('SELECT octet_length(progress::text) FROM catalog_intro_runs'));
        self::assertSame($windowCount * 6000, (int) $this->connection->fetchOne('SELECT sum(octet_length(words)) FROM catalog_intro_windows'));
        self::assertSame($versionBefore, $this->connection->fetchOne('SELECT min(xmin::text) FROM catalog_intro_windows'));
        $next = $this->runs->claim();
        self::assertNotNull($next);
        self::assertCount($windowCount, $next['state']['windows']);
        self::assertCount(1500, $this->runs->loadWindow($next, $windows[1000]['key']));
    }

    public function testOversizedScratchCanBeTerminatedWithoutRepeatedAutomaticRetries(): void
    {
        $claim = $this->runs->claim();
        self::assertNotNull($claim);
        $this->connection->executeStatement('UPDATE catalog_intro_runs SET scratch_bytes = 268435455');
        try {
            $this->runs->finish($claim, ['windows' => [['key' => hash('sha256', 'over-budget'), 'words' => [1]]]], false, []);
            self::fail('The scratch budget must refuse the next word.');
        } catch (IntroAnalysisCapacityExceeded $error) {
            self::assertStringContainsString('256 MiB', $error->getMessage());
            $this->runs->release($claim, true);
        }
        self::assertFalse($this->runs->pending());
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT scratch_bytes FROM catalog_intro_runs'));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM catalog_intro_windows'));
    }

    public function testSupersessionRemovesTheOldGenerationScratch(): void
    {
        $claim = $this->runs->claim();
        self::assertNotNull($claim);
        $this->runs->finish($claim, ['windows' => [['key' => hash('sha256', 'superseded'), 'words' => [1, 2, 3]]]], false, []);
        $this->runs->requestSeason($this->library, $this->season);
        $replacement = $this->runs->claim();
        self::assertNotNull($replacement);
        self::assertSame([], $replacement['state']);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT scratch_bytes FROM catalog_intro_runs'));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM catalog_intro_windows'));
    }

    public function testMissingScratchRestartsTheGenerationInsteadOfKeepingAnUnreadableCursor(): void
    {
        $claim = $this->runs->claim();
        self::assertNotNull($claim);
        $key = hash('sha256', 'lost-window');
        $this->runs->finish($claim, ['windows' => [['key' => $key, 'words' => [1, 2, 3]]]], false, []);
        $this->connection->executeStatement('DELETE FROM catalog_intro_windows');
        $resumed = $this->runs->claim();
        self::assertNotNull($resumed);
        try {
            $this->runs->loadWindow($resumed, $key);
            self::fail('Lost scratch must not be interpreted as an empty audio match.');
        } catch (IntroAnalysisScratchMissing) {
            $this->runs->release($resumed, discardProgress: true);
        }
        self::assertSame('{}', $this->connection->fetchOne('SELECT progress::text FROM catalog_intro_runs'));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT scratch_bytes FROM catalog_intro_runs'));
        self::assertTrue($this->runs->status($this->library->toString(), $this->season->toString())['pending']);
    }

    public function testDetectorResumesWithTwoDatabaseBackedWindowsAndLoadsOnlyThePair(): void
    {
        $words = [];
        for ($index = 0; $index < 250; ++$index) {
            $words[] = crc32('intro-word-' . $index);
        }
        $extractor = $this->createStub(IntroAudioExtractorInterface::class);
        $extractor->method('extract')->willReturn(new AudioFingerprint($words, 123.0, 0.0, 'test'));
        $detector = new IntroDetector($extractor);
        $sources = [];
        foreach (['first', 'second'] as $file) {
            $sources[] = ['linkId' => Uuid::v7()->toString(), 'episodeId' => Uuid::v7()->toString(), 'fileId' => $file, 'fileHash' => $file, 'path' => '/media/tv/' . $file . '.mkv', 'durationMs' => 180000, 'audioStreamIndex' => 1, 'sourceTimestampOrigin' => 0.0, 'chapters' => []];
        }
        for ($turn = 0; $turn < 2; ++$turn) {
            $claim = $this->runs->claim();
            self::assertNotNull($claim);
            $result = $detector->advance($sources, $claim['state']);
            self::assertFalse($result['complete']);
            $this->runs->finish($claim, $result['state'], false, []);
        }
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT count(*) FROM catalog_intro_windows'));
        $claim = $this->runs->claim();
        self::assertNotNull($claim);
        self::assertArrayNotHasKey('words', $claim['state']['windows'][0]);
        self::assertArrayNotHasKey('words', $claim['state']['windows'][1]);
        $loads = 0;
        $result = $detector->advance($sources, $claim['state'], null, function (array $window) use ($claim, &$loads): array {
            ++$loads;
            return $this->runs->loadWindow($claim, $window['key']);
        });
        self::assertTrue($result['complete']);
        self::assertSame(2, $loads);
        self::assertSame('fingerprint', $result['results'][$sources[0]['linkId']]['source']);
        self::assertSame('fingerprint', $result['results'][$sources[1]['linkId']]['source']);
    }

    #[DataProvider('publicationChanges')]
    public function testPublicationWaitsForPlacementWriterAndRejectsStaleGeneration(string $change): void
    {
        $this->connection->executeStatement("ALTER TABLE libraries ADD type text DEFAULT 'tv_show'");
        $this->connection->executeStatement('ALTER TABLE tv_seasons ADD season_number integer DEFAULT 1');
        $this->connection->executeStatement('ALTER TABLE tv_episodes ADD public_id text, ADD episode_number integer, ADD name text');
        $this->connection->executeStatement('ALTER TABLE videos ADD public_id text');
        require_once dirname(__DIR__, 2) . '/migrations/Version20261128170000.php';
        $migration = new Version20261128170000($this->connection, new NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $query) {
            $statement = $query->getStatement() |> ltrim(...);
            if (str_starts_with($statement, 'CREATE TABLE')) {
                $this->connection->executeStatement($query->getStatement());
            }
        }
        $series = $this->connection->fetchOne('SELECT id FROM tv_series');
        $episode = Uuid::v7()->toString();
        $video = Uuid::v7()->toString();
        $placement = Uuid::v7()->toString();
        $link = Uuid::v7()->toString();
        $file = Uuid::v7()->toString();
        $this->connection->insert('tv_episodes', ['id' => $episode, 'season_id' => $this->season->toString(), 'series_id' => $series, 'public_id' => (new PublicId())->toString(), 'episode_number' => 1, 'name' => 'Pilot']);
        $this->connection->insert('videos', ['id' => $video, 'public_id' => (new PublicId())->toString(), 'hash' => 'original', 'probe' => '{"duration":120}']);
        $this->connection->insert('video_placements', ['id' => $placement, 'library_id' => $this->library->toString(), 'series_id' => $series, 'video_id' => $video, 'relative_path' => 'pilot.mkv']);
        $this->connection->insert('video_placement_episode', ['id' => $link, 'episode_id' => $episode, 'placement_id' => $placement]);
        $this->connection->insert('library_file_index', ['id' => $file, 'library_id' => $this->library->toString(), 'path' => '/media/tv/pilot.mkv', 'hash' => 'original', 'available' => true]);
        $manager = ArtistImportIdentityRace::entityManager($this->connection);
        $decisions = new IntroDecisionStore($manager, new LibraryFileAvailability(new LibraryFileIndexRepository($manager)));
        $runs = new DbalIntroAnalysisRuns($this->connection, $decisions);
        $baseline = $runs->claim();
        self::assertNotNull($baseline);
        self::assertTrue($runs->finish($baseline, ['version' => 'baseline', 'hashes' => [$link => 'original']], true, [
            $link => ['source' => 'chapter', 'startMs' => 1000, 'endMs' => 2000],
        ]));
        self::assertSame(2000, (int) $this->connection->fetchOne('SELECT end_ms FROM catalog_intro_decisions WHERE link_id = ?', [$link]));
        $runs->requestSeason($this->library, $this->season);
        $claim = $runs->claim();
        self::assertNotNull($claim);
        $writerPid = (int) $this->connection->fetchOne('SELECT pg_backend_pid()');
        $this->connection->beginTransaction();
        if ($change === 'move') {
            $this->connection->fetchOne('SELECT id FROM tv_series WHERE id = ? FOR UPDATE', [$series]);
        } else {
            $this->connection->fetchOne('SELECT id FROM library_file_index WHERE id = ? FOR UPDATE', [$file]);
        }
        $process = new Process([PHP_BINARY, dirname(__DIR__) . '/Fixtures/Catalog/intro-publication-race.php', $this->schema, json_encode($claim, JSON_THROW_ON_ERROR), $link]);
        $process->setTimeout(10);
        $waiting = false;
        try {
            $process->start();
            $process->waitUntil(static fn(string $type, string $output): bool => str_contains($output, 'ready'));
            $deadline = microtime(true) + 1;
            do {
                $this->connection->executeQuery('SELECT pg_stat_clear_snapshot()')->free();
                $waiting = (bool) $this->connection->fetchOne(
                    "SELECT EXISTS (SELECT 1 FROM pg_stat_activity WHERE application_name = :name AND wait_event_type = 'Lock' AND CAST(:writer AS integer) = ANY(pg_blocking_pids(pid)))",
                    ['name' => $this->schema . '_publication', 'writer' => $writerPid],
                );
                if ($waiting || !$process->isRunning()) {
                    break;
                }
                usleep(10000);
            } while (microtime(true) < $deadline);
            self::assertTrue($waiting, 'Publication must wait for this uncommitted placement writer.');
            if ($change === 'move') {
                $nextSeason = Uuid::v7()->toString();
                $this->connection->insert('tv_seasons', ['id' => $nextSeason, 'series_id' => $series, 'season_number' => 2]);
                $nextEpisode = Uuid::v7()->toString();
                $this->connection->insert('tv_episodes', ['id' => $nextEpisode, 'season_id' => $nextSeason, 'series_id' => $series, 'public_id' => (new PublicId())->toString(), 'episode_number' => 1, 'name' => 'Replacement placement']);
                $this->connection->update('video_placement_episode', ['episode_id' => $nextEpisode], ['id' => $link]);
            } else {
                $this->connection->update('library_file_index', ['hash' => 'replacement'], ['id' => $file]);
                $this->connection->update('videos', ['hash' => 'replacement'], ['id' => $video]);
            }
            $this->connection->commit();
            $process->wait();
            self::assertTrue($process->isSuccessful(), $process->getErrorOutput());
            self::assertStringContainsString('"finished":false', $process->getOutput());
        } finally {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            if ($process->isRunning()) {
                $process->stop();
            }
        }
        self::assertSame(2000, (int) $this->observer->fetchOne('SELECT end_ms FROM catalog_intro_decisions WHERE link_id = ?', [$link]));
        $status = $this->observer->fetchAssociative('SELECT requested_generation, completed_generation FROM catalog_intro_runs WHERE library_id = ? AND season_id = ?', [$this->library->toString(), $this->season->toString()]);
        self::assertGreaterThan($claim['generation'], (int) $status['requested_generation']);
        self::assertLessThan((int) $status['requested_generation'], (int) $status['completed_generation']);
        self::assertTrue($runs->status($this->library->toString(), $this->season->toString())['pending']);
    }

    /** @return iterable<string, array{string}> */
    public static function publicationChanges(): iterable
    {
        yield 'placement moves to another season episode' => ['move'];
        yield 'file hash is replaced' => ['replacement'];
    }

    /** @return iterable<string, array{int}> */
    public static function seasonSizes(): iterable
    {
        yield '24 full-length episodes' => [24];
        yield '100 full-length episodes' => [100];
    }

}
