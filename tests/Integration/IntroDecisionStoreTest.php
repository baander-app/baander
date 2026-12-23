<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Catalog\Application\Model\IntroDecision;
use App\Catalog\Infrastructure\Doctrine\Repository\IntroDecisionStore;
use App\Library\Infrastructure\LibraryFileAvailability;
use App\Library\Application\Port\LibraryFileAvailabilityInterface;
use App\Library\Infrastructure\Doctrine\Repository\LibraryFileIndexRepository;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Shared\BlockedLockWait;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Tools\DsnParser;
use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use DoctrineMigrations\Version20261128170000;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
use Doctrine\ORM\ORMSetup;

final class IntroDecisionStoreTest extends TestCase
{
    private Connection $connection;
    private IntroDecisionStore $store;
    private EntityManager $manager;
    private string $schema;
    private string $library;
    private string $placement;
    private string $video;
    private string $link;
    private string $episode;
    private string $episodePublic;
    private string $videoPublic;

    protected function setUp(): void
    {
        $url = getenv('OUTBOX_TEST_DATABASE_URL');
        if (!$url) {
            self::markTestSkipped('Requires disposable PostgreSQL.');
        }
        $this->connection = DriverManager::getConnection(new DsnParser(['postgresql' => 'pdo_pgsql'])->parse($url));
        $this->schema = 'intro_decision_' . bin2hex(random_bytes(8));
        $this->connection->executeStatement('CREATE SCHEMA ' . $this->schema);
        $this->connection->executeStatement('SET search_path TO ' . $this->schema . ', public');
        $this->connection->executeStatement('CREATE TABLE libraries (id UUID PRIMARY KEY, path TEXT NOT NULL, type TEXT NOT NULL)');
        $this->connection->executeStatement('CREATE TABLE videos (id UUID PRIMARY KEY, public_id TEXT, hash TEXT, path TEXT, probe JSONB)');
        $this->connection->executeStatement('CREATE TABLE video_placements (id UUID PRIMARY KEY, public_id TEXT DEFAULT substr(md5(random()::text), 1, 21), library_id UUID, video_id UUID, relative_path TEXT)');
        $this->connection->executeStatement('CREATE TABLE tv_series (id UUID PRIMARY KEY, name TEXT)');
        $this->connection->executeStatement('CREATE TABLE tv_seasons (id UUID PRIMARY KEY, public_id TEXT DEFAULT substr(md5(random()::text), 1, 21), series_id UUID, season_number INTEGER)');
        $this->connection->executeStatement('CREATE TABLE tv_episodes (id UUID PRIMARY KEY, public_id TEXT, season_id UUID, episode_number INTEGER, name TEXT)');
        $this->connection->executeStatement('CREATE TABLE video_placement_episode (id UUID PRIMARY KEY, placement_id UUID, episode_id UUID, sort_order INTEGER DEFAULT 0)');
        $this->connection->executeStatement('CREATE TABLE library_file_index (id UUID PRIMARY KEY, library_id UUID, path TEXT, hash TEXT, available BOOLEAN)');
        $this->library = Uuid::v7()->toString();
        $this->connection->insert('libraries', ['id' => $this->library, 'path' => '/media/tv', 'type' => 'tv_show']);
        require_once dirname(__DIR__, 2) . '/migrations/Version20261128170000.php';
        $migration = new Version20261128170000($this->connection, new NullLogger());
        $migration->up(new Schema());
        foreach ($migration->getSql() as $query) {
            $this->connection->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
        }
        $configuration = ORMSetup::createAttributeMetadataConfiguration([dirname(__DIR__, 2) . '/src'], true);
        $configuration->setNamingStrategy(new UnderscoreNamingStrategy());
        $configuration->enableNativeLazyObjects(true);
        $this->manager = new EntityManager($this->connection, $configuration);
        $this->store = new IntroDecisionStore($this->manager, new LibraryFileAvailability(new LibraryFileIndexRepository($this->manager)));
        $this->placement = Uuid::v7()->toString();
        $this->video = Uuid::v7()->toString();
        $this->link = Uuid::v7()->toString();
        $this->episode = Uuid::v7()->toString();
        $this->episodePublic = (new PublicId())->toString();
        $this->videoPublic = (new PublicId())->toString();
        $this->connection->insert('videos', ['id' => $this->video, 'public_id' => $this->videoPublic, 'hash' => 'original', 'path' => '/other/library/file.mkv', 'probe' => '{"duration":3600.125}']);
        $this->connection->insert('video_placements', ['id' => $this->placement, 'library_id' => $this->library, 'video_id' => $this->video, 'relative_path' => 'file.mkv']);
        $this->connection->insert('tv_episodes', ['id' => $this->episode, 'public_id' => $this->episodePublic, 'episode_number' => 1, 'name' => 'Pilot']);
        $this->connection->insert('video_placement_episode', ['id' => $this->link, 'placement_id' => $this->placement, 'episode_id' => $this->episode]);
        $this->connection->insert('library_file_index', ['id' => Uuid::v7()->toString(), 'library_id' => $this->library, 'path' => '/media/tv/file.mkv', 'hash' => 'original', 'available' => true]);
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) {
            while ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            $this->connection->executeStatement('DROP SCHEMA ' . $this->schema . ' CASCADE');
            $this->connection->close();
        }
    }

    public function testAnalysisDefaultsOffAndManualVetoSurvivesReruns(): void
    {
        self::assertFalse($this->store->saveAutomatic($this->decision('chapter')));
        self::assertTrue($this->store->saveManual($this->decision('manual', null, null)));
        $this->enable();
        self::assertFalse($this->store->saveAutomatic($this->decision('fingerprint')));
        self::assertFalse($this->store->deleteAutomatic(Uuid::fromString($this->link), 'original'));
        self::assertSame('no_intro', $this->store->find(Uuid::fromString($this->link))?->outcome);
    }

    public function testScopedPlaybackResolvesPhysicalLibraryPathAndFractionalProbeDuration(): void
    {
        $scope = LibraryReadScope::restricted([Uuid::fromString($this->library)]);
        $placement = $this->store->findPlacement(new PublicId($this->episodePublic), new PublicId($this->videoPublic), $scope);
        self::assertNotNull($placement);
        self::assertSame('/media/tv/file.mkv', $placement->path);
        self::assertSame(3600125, $placement->durationMs);
        self::assertNull($this->store->findPlacement(new PublicId($this->episodePublic), new PublicId($this->videoPublic), LibraryReadScope::none()));
    }

    public function testPlaybackReadKeepsOneSnapshotAcrossAssignmentRemoval(): void
    {
        self::assertTrue($this->store->saveManual($this->decision('manual')));
        $other = DriverManager::getConnection($this->connection->getParams());
        $other->executeStatement('SET search_path TO ' . $this->schema . ', public');
        $actualFiles = new LibraryFileAvailability(new LibraryFileIndexRepository($this->manager));
        $files = $this->createStub(LibraryFileAvailabilityInterface::class);
        $deleted = false;
        $files->method('findAvailableHashesByPaths')->willReturnCallback(function (Uuid $libraryId, array $paths) use ($other, $actualFiles, &$deleted): array {
            if (!$deleted) {
                $other->delete('video_placement_episode', ['id' => $this->link]);
                $deleted = true;
            }

            return $actualFiles->findAvailableHashesByPaths($libraryId, $paths);
        });
        $store = new IntroDecisionStore($this->manager, $files);
        try {
            $result = $store->forPlayback(new PublicId($this->episodePublic), new PublicId($this->videoPublic), LibraryReadScope::unrestricted());
            self::assertNotNull($result);
            self::assertSame($this->link, $result['placement']->linkId->toString());
            self::assertCount(1, $result['intervals']);
            self::assertFalse($this->connection->isTransactionActive());
            self::assertNull($store->forPlayback(new PublicId($this->episodePublic), new PublicId($this->videoPublic), LibraryReadScope::unrestricted()));
        } finally {
            $other->close();
        }
    }

    public function testPlaybackReadPreservesAnExternallyOwnedTransaction(): void
    {
        self::assertTrue($this->store->saveManual($this->decision('manual')));
        $native = $this->connection->getNativeConnection();
        self::assertInstanceOf(PDO::class, $native);
        $native->beginTransaction();
        try {
            $this->connection->fetchOne('SELECT 1');
            self::assertFalse($this->connection->isTransactionActive());
            $result = $this->store->forPlayback(new PublicId($this->episodePublic), new PublicId($this->videoPublic), LibraryReadScope::unrestricted());
            self::assertNotNull($result);
            self::assertTrue($native->inTransaction());
        } finally {
            $native->rollBack();
        }
    }

    public function testChangedOrUnavailablePhysicalFileInvalidatesReadAndWrite(): void
    {
        self::assertTrue($this->store->saveManual($this->decision('manual')));
        $this->connection->executeStatement("UPDATE library_file_index SET hash = 'replacement'");
        self::assertNull($this->store->find(Uuid::fromString($this->link)));
        self::assertFalse($this->store->saveManual($this->decision('manual')));
        self::assertSame([], $this->store->introSegmentsForPlacement(Uuid::fromString($this->placement)));
        $this->connection->executeStatement("UPDATE library_file_index SET hash = 'original', available = false");
        self::assertNull($this->store->find(Uuid::fromString($this->link)));
    }

    public function testNewFileHashRetiresManualTimelineAndDisablingKeepsPublishedInterval(): void
    {
        self::assertTrue($this->store->saveManual($this->decision('manual')));
        $this->enable();
        $this->connection->executeStatement("UPDATE videos SET hash = 'replacement'");
        $this->connection->executeStatement("UPDATE library_file_index SET hash = 'replacement'");
        self::assertNull($this->store->find(Uuid::fromString($this->link)));
        self::assertFalse($this->store->saveAutomatic($this->decision('chapter')));
        self::assertTrue($this->store->saveAutomatic(new IntroDecision(
            Uuid::fromString($this->link), 'replacement', 'test-v2', 'fingerprint', 'interval', 2000, 62000,
        )));
        $this->connection->executeStatement('UPDATE libraries SET intro_analysis_enabled = false');
        self::assertSame(2000, $this->store->find(Uuid::fromString($this->link))?->startMs);
        self::assertFalse($this->store->deleteAutomatic(Uuid::fromString($this->link), 'replacement'));
    }

    public function testParentRemovalAfterReadDoesNotRecreateDecision(): void
    {
        self::assertTrue($this->store->saveManual($this->decision('manual')));
        self::assertNotNull($this->store->find(Uuid::fromString($this->link)));
        $this->connection->delete('video_placement_episode', ['id' => $this->link]);
        self::assertFalse($this->store->saveManual($this->decision('manual')));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM catalog_intro_decisions'));
    }

    public function testDistinctOccurrencesShareFileButCannotOverlap(): void
    {
        $secondLink = Uuid::v7();
        $secondEpisode = Uuid::v7();
        $this->connection->insert('tv_episodes', ['id' => $secondEpisode->toString(), 'public_id' => (new PublicId())->toString(), 'episode_number' => 2, 'name' => 'Second']);
        $this->connection->insert('video_placement_episode', ['id' => $secondLink->toString(), 'placement_id' => $this->placement, 'episode_id' => $secondEpisode->toString()]);
        self::assertTrue($this->store->saveManual($this->decision('manual', 190000, 270000)));
        self::assertTrue($this->store->saveManual(new IntroDecision($secondLink, 'original', 'test-v1', 'manual', 'interval', 1640000, 1720000)));
        self::assertCount(2, $this->store->introSegmentsForPlacement(Uuid::fromString($this->placement)));
        $this->expectException(InvalidArgumentException::class);
        $this->store->saveManual(new IntroDecision($secondLink, 'original', 'test-v1', 'manual', 'interval', 200000, 280000));
    }

    public function testSameEpisodeEditionsAndSharedBytesInOtherLibrariesKeepSeparateDecisions(): void
    {
        self::assertTrue($this->store->saveManual($this->decision('manual')));
        foreach ([true, false] as $sameLibrary) {
            $library = $sameLibrary ? $this->library : Uuid::v7()->toString();
            $video = $sameLibrary ? Uuid::v7()->toString() : $this->video;
            $hash = $sameLibrary ? 'edition-two' : 'original';
            $path = $sameLibrary ? 'edition-two.mkv' : 'file.mkv';
            if (!$sameLibrary) {
                $this->connection->insert('libraries', ['id' => $library, 'path' => '/media/second', 'type' => 'tv_show']);
            } else {
                $this->connection->insert('videos', ['id' => $video, 'public_id' => (new PublicId())->toString(), 'hash' => $hash, 'path' => '/unused', 'probe' => '{"duration":3600}']);
            }
            $placement = Uuid::v7()->toString();
            $link = Uuid::v7();
            $this->connection->insert('video_placements', ['id' => $placement, 'library_id' => $library, 'video_id' => $video, 'relative_path' => $path]);
            $this->connection->insert('video_placement_episode', ['id' => $link->toString(), 'placement_id' => $placement, 'episode_id' => $this->episode]);
            $this->connection->insert('library_file_index', ['id' => Uuid::v7()->toString(), 'library_id' => $library, 'path' => ($sameLibrary ? '/media/tv/' : '/media/second/') . $path, 'hash' => $hash, 'available' => true]);
            self::assertNull($this->store->find($link));
            self::assertTrue($this->store->saveManual(new IntroDecision($link, $hash, 'test-v1', 'manual', 'interval', 2000, 62000)));
            self::assertSame(2000, $this->store->find($link)?->startMs);
        }
        self::assertSame(1000, $this->store->find(Uuid::fromString($this->link))?->startMs);
    }

    public function testMigrationUsesNamedConstraintsAndFalseDefaultForExistingLibraries(): void
    {
        self::assertFalse($this->connection->fetchOne('SELECT intro_analysis_enabled FROM libraries WHERE id = ?', [$this->library]));
        $constraints = $this->connection->fetchFirstColumn("SELECT conname FROM pg_constraint WHERE conrelid = 'catalog_intro_decisions'::regclass AND contype IN ('p', 'u', 'f', 'c') ORDER BY conname");
        self::assertSame([
            'catalog_intro_decisions_pkey',
            'chk_catalog_intro_decisions_evidence',
            'chk_catalog_intro_decisions_interval',
            'chk_catalog_intro_decisions_source',
            'chk_catalog_intro_decisions_type',
            'fk_catalog_intro_decisions_link_id',
            'uniq_catalog_intro_decisions_link_id_segment_type',
        ], $constraints);
    }

    public function testSeasonListingAndPlacementsKeepTheLibraryScope(): void
    {
        $series = Uuid::v7()->toString();
        $season = Uuid::v7();
        $seasonPublic = new PublicId();
        $this->connection->insert('tv_series', ['id' => $series, 'name' => 'Example series']);
        $this->connection->insert('tv_seasons', ['id' => $season->toString(), 'public_id' => $seasonPublic->toString(), 'series_id' => $series, 'season_number' => 1]);
        $this->connection->update('tv_episodes', ['season_id' => $season->toString()], ['id' => $this->episode]);
        $secondSeason = Uuid::v7()->toString();
        $secondSeasonPublic = new PublicId();
        $secondEpisode = Uuid::v7()->toString();
        $this->connection->insert('tv_seasons', ['id' => $secondSeason, 'public_id' => $secondSeasonPublic->toString(), 'series_id' => $series, 'season_number' => 2]);
        $this->connection->insert('tv_episodes', ['id' => $secondEpisode, 'public_id' => (new PublicId())->toString(), 'season_id' => $secondSeason, 'episode_number' => 1, 'name' => 'Next season']);
        $this->connection->insert('video_placement_episode', ['id' => Uuid::v7()->toString(), 'placement_id' => $this->placement, 'episode_id' => $secondEpisode]);
        $placements = $this->store->seasonPlacements(Uuid::fromString($this->library), $season);
        self::assertCount(1, $placements);
        self::assertSame($this->connection->fetchOne('SELECT public_id FROM video_placements WHERE id = ?', [$this->placement]), $placements[0]->placementPublicId->toString());
        self::assertEquals($season, $this->store->resolveSeason(Uuid::fromString($this->library), $seasonPublic));
        self::assertNull($this->store->resolveSeason(Uuid::v7(), $seasonPublic));
        self::assertNull($this->store->resolveSeason(Uuid::fromString($this->library), new PublicId()));
        self::assertCount(2, $placements[0]->fileEpisodes);
        self::assertContains(['episodeId' => $secondEpisode, 'seasonNumber' => 2, 'episodeNumber' => 1], $placements[0]->fileEpisodes);
        self::assertSame([], $this->store->seasonPlacements(Uuid::v7(), $season));
        self::assertSame([
            ['seasonId' => $seasonPublic->toString(), 'seasonNumber' => 1, 'seriesTitle' => 'Example series'],
            ['seasonId' => $secondSeasonPublic->toString(), 'seasonNumber' => 2, 'seriesTitle' => 'Example series'],
        ], $this->store->seasons(Uuid::fromString($this->library)));
    }

    public function testDurationAndDatabaseNullBoundaryConstraints(): void
    {
        try {
            $this->store->saveManual($this->decision('manual', 0, 3600126));
            self::fail('An interval beyond the probe duration was accepted.');
        } catch (InvalidArgumentException) {
        }
        self::assertTrue($this->store->saveManual($this->decision('manual', 0, 3600125)));
        $this->expectException(DriverException::class);
        $this->connection->executeStatement('UPDATE catalog_intro_decisions SET start_ms = NULL');
    }

    public function testAutomaticWriteWaitsForManualCommitAndKeepsItsDecision(): void
    {
        $this->enable();
        $this->connection->beginTransaction();
        self::assertTrue($this->store->saveManual($this->decision('manual')));
        $script = <<<'CODE'
            require $argv[1] . '/vendor/autoload.php';
            \App\Shared\Infrastructure\Doctrine\Type\CustomTypesRegistrar::register();
            $connection = \Doctrine\DBAL\DriverManager::getConnection((new \Doctrine\DBAL\Tools\DsnParser(['postgresql' => 'pdo_pgsql']))->parse(getenv('OUTBOX_TEST_DATABASE_URL')));
            $connection->executeStatement('SET search_path TO ' . $argv[2] . ', public');
            $connection->executeStatement("SELECT set_config('application_name', ?, false)", [$argv[2]]);
            $configuration = \Doctrine\ORM\ORMSetup::createAttributeMetadataConfiguration([$argv[1] . '/src'], true);
            $configuration->setNamingStrategy(new \Doctrine\ORM\Mapping\UnderscoreNamingStrategy());
            $configuration->enableNativeLazyObjects(true);
            $manager = new \Doctrine\ORM\EntityManager($connection, $configuration);
            $files = new \App\Library\Infrastructure\LibraryFileAvailability(new \App\Library\Infrastructure\Doctrine\Repository\LibraryFileIndexRepository($manager));
            $store = new \App\Catalog\Infrastructure\Doctrine\Repository\IntroDecisionStore($manager, $files);
            $saved = $store->saveAutomatic(new \App\Catalog\Application\Model\IntroDecision(\App\Shared\Domain\Model\Uuid::fromString($argv[3]), 'original', 'worker-v1', 'chapter', 'interval', 10000, 60000));
            echo $saved ? 'saved' : 'guarded';
            CODE;
        $output = tmpfile();
        self::assertIsResource($output);
        $process = proc_open(
            [PHP_BINARY, '-r', $script, '--', dirname(__DIR__, 2), $this->schema, $this->link],
            [0 => ['file', '/dev/null', 'r'], 1 => $output, 2 => $output],
            $pipes,
        );
        self::assertIsResource($process);
        try {
            // The worker waits for the administrator's transaction.
            BlockedLockWait::awaitTestSession($this->connection, ['process' => $process, 'output' => $output, 'application' => $this->schema], 20);
            $this->connection->commit();
            $status = proc_close($process);
            rewind($output);
            $result = stream_get_contents($output);
            self::assertSame(0, $status, (string) $result);
            self::assertSame('guarded', $result);
        } finally {
            if (is_resource($process)) {
                proc_terminate($process, 9);
                proc_close($process);
            }
            fclose($output);
        }
        self::assertSame('manual', $this->store->find(Uuid::fromString($this->link))?->source);
    }

    private function enable(): void
    {
        $this->connection->executeStatement('UPDATE libraries SET intro_analysis_enabled = true');
    }

    private function decision(string $source, ?int $start = 1000, ?int $end = 61000): IntroDecision
    {
        return new IntroDecision(Uuid::fromString($this->link), 'original', 'test-v1', $source, $start === null ? 'no_intro' : 'interval', $start, $end);
    }
}
