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
use App\Tests\Support\FixtureTables;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Tools\DsnParser;
use InvalidArgumentException;
use PDO;
use PHPUnit\Framework\TestCase;
use App\Shared\Domain\ValueObject\LibraryReadScope;
use App\Tests\Support\LockOrder\RecordedConnection;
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
    private string $series;
    private Uuid $season;
    private PublicId $seasonPublic;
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
        $this->connection = RecordedConnection::open(new DsnParser(['postgresql' => 'pdo_pgsql'])->parse($url));
        $this->schema = 'intro_decision_' . bin2hex(random_bytes(8));
        $this->connection->executeStatement('CREATE SCHEMA ' . $this->schema);
        $this->connection->executeStatement('SET search_path TO ' . $this->schema . ', public');
        FixtureTables::copy($this->connection, [
            'libraries', 'tv_series', 'tv_seasons', 'tv_episodes', 'videos', 'video_placements', 'video_placement_episode',
            'library_file_index', 'catalog_intro_decisions',
        ]);
        $this->library = $this->insertLibrary('tv');
        $this->series = Uuid::v7()->toString();
        $this->connection->insert('tv_series', [
            'id' => $this->series, 'public_id' => new PublicId()->toString(), 'library_id' => $this->library,
            'folder_path' => 'Example series', 'name' => 'Example series', 'created_at' => 'now', 'updated_at' => 'now',
        ]);
        $this->season = Uuid::v7();
        $this->seasonPublic = new PublicId();
        $this->insertSeason($this->season, $this->seasonPublic, 1);
        $configuration = ORMSetup::createAttributeMetadataConfiguration([dirname(__DIR__, 2) . '/src'], true);
        $configuration->setNamingStrategy(new UnderscoreNamingStrategy());
        $configuration->enableNativeLazyObjects(true);
        $this->manager = new EntityManager($this->connection, $configuration);
        $this->store = new IntroDecisionStore($this->manager, $this->manager->getConnection(), new LibraryFileAvailability(new LibraryFileIndexRepository($this->manager)));
        $this->episodePublic = new PublicId()->toString();
        $this->videoPublic = new PublicId()->toString();
        $this->video = $this->insertVideo('original', '{"duration":3600.125}', $this->videoPublic);
        $this->placement = $this->insertPlacement($this->library, $this->video, 'file.mkv');
        $this->episode = $this->insertEpisode($this->season, 1, 'Pilot', $this->episodePublic);
        $this->link = $this->insertLink($this->placement, $this->episode);
        $this->insertIndexedFile($this->library, '/media/tv/file.mkv', 'original');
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
        $other = RecordedConnection::open($this->connection->getParams());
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
        $store = new IntroDecisionStore($this->manager, $this->manager->getConnection(), $files);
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
        $secondEpisode = $this->insertEpisode($this->season, 2, 'Second');
        $secondLink = Uuid::fromString($this->insertLink($this->placement, $secondEpisode, 1));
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
            $hash = $sameLibrary ? 'edition-two' : 'original';
            $path = $sameLibrary ? 'edition-two.mkv' : 'file.mkv';
            $library = $sameLibrary ? $this->library : $this->insertLibrary('second');
            $video = $sameLibrary ? $this->insertVideo($hash, '{"duration":3600}') : $this->video;
            $link = Uuid::fromString($this->insertLink($this->insertPlacement($library, $video, $path), $this->episode));
            $this->insertIndexedFile($library, ($sameLibrary ? '/media/tv/' : '/media/second/') . $path, $hash);
            self::assertNull($this->store->find($link));
            self::assertTrue($this->store->saveManual(new IntroDecision($link, $hash, 'test-v1', 'manual', 'interval', 2000, 62000)));
            self::assertSame(2000, $this->store->find($link)?->startMs);
        }
        self::assertSame(1000, $this->store->find(Uuid::fromString($this->link))?->startMs);
    }

    public function testDecisionsKeepTheirNamedConstraintsAndLibrariesStartWithoutAnalysis(): void
    {
        self::assertFalse($this->connection->fetchOne('SELECT intro_analysis_enabled FROM libraries WHERE id = ?', [$this->library]));
        $constraints = $this->connection->fetchFirstColumn("SELECT conname FROM pg_constraint WHERE conrelid = 'public.catalog_intro_decisions'::regclass AND contype IN ('p', 'u', 'f', 'c') ORDER BY conname");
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
        $secondSeason = Uuid::v7();
        $secondSeasonPublic = new PublicId();
        $this->insertSeason($secondSeason, $secondSeasonPublic, 2);
        $secondEpisode = $this->insertEpisode($secondSeason, 1, 'Next season');
        $this->insertLink($this->placement, $secondEpisode, 1);
        $placements = $this->store->seasonPlacements(Uuid::fromString($this->library), $this->season);
        self::assertCount(1, $placements);
        self::assertSame($this->connection->fetchOne('SELECT public_id FROM video_placements WHERE id = ?', [$this->placement]), $placements[0]->placementPublicId->toString());
        self::assertEquals($this->season, $this->store->resolveSeason(Uuid::fromString($this->library), $this->seasonPublic));
        self::assertNull($this->store->resolveSeason(Uuid::v7(), $this->seasonPublic));
        self::assertNull($this->store->resolveSeason(Uuid::fromString($this->library), new PublicId()));
        self::assertCount(2, $placements[0]->fileEpisodes);
        self::assertContains(['episodeId' => $secondEpisode, 'seasonNumber' => 2, 'episodeNumber' => 1], $placements[0]->fileEpisodes);
        self::assertSame([], $this->store->seasonPlacements(Uuid::v7(), $this->season));
        self::assertSame([
            ['seasonId' => $this->seasonPublic->toString(), 'seasonNumber' => 1, 'seriesTitle' => 'Example series'],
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
            $store = new \App\Catalog\Infrastructure\Doctrine\Repository\IntroDecisionStore($manager, $manager->getConnection(), $files);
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

    private function insertLibrary(string $slug): string
    {
        return $this->insertRow('libraries', [
            'public_id' => new PublicId()->toString(), 'name' => $slug, 'slug' => $slug, 'path' => '/media/' . $slug, 'type' => 'tv_show',
            'created_at' => 'now', 'updated_at' => 'now',
        ]);
    }

    private function insertSeason(Uuid $id, PublicId $publicId, int $number): void
    {
        $this->connection->insert('tv_seasons', [
            'id' => $id->toString(), 'public_id' => $publicId->toString(), 'series_id' => $this->series, 'season_number' => $number,
        ]);
    }

    private function insertEpisode(Uuid $season, int $number, string $name, ?string $publicId = null): string
    {
        return $this->insertRow('tv_episodes', [
            'public_id' => $publicId ?? new PublicId()->toString(), 'series_id' => $this->series, 'season_id' => $season->toString(),
            'episode_number' => $number, 'name' => $name,
        ]);
    }

    private function insertVideo(string $hash, string $probe, ?string $publicId = null): string
    {
        return $this->insertRow('videos', [
            'public_id' => $publicId ?? new PublicId()->toString(), 'hash' => $hash, 'path' => '/other/library/' . $hash . '.mkv', 'probe' => $probe,
            'created_at' => 'now', 'updated_at' => 'now',
        ]);
    }

    private function insertPlacement(string $library, string $video, string $path): string
    {
        return $this->insertRow('video_placements', [
            'public_id' => new PublicId()->toString(), 'library_id' => $library, 'series_id' => $this->series, 'video_id' => $video,
            'relative_path' => $path, 'created_at' => 'now',
        ]);
    }

    private function insertLink(string $placement, string $episode, int $order = 0): string
    {
        return $this->insertRow('video_placement_episode', ['placement_id' => $placement, 'episode_id' => $episode, 'sort_order' => $order]);
    }

    private function insertIndexedFile(string $library, string $path, string $hash): void
    {
        $this->insertRow('library_file_index', [
            'library_id' => $library, 'path' => $path, 'hash' => $hash,
            'size' => 100, 'extension' => 'mkv', 'modified_at' => 1, 'discovered_at' => 'now', 'available' => 'true',
        ]);
    }

    /** @param array<string, int|string> $values */
    private function insertRow(string $table, array $values): string
    {
        $id = Uuid::v7()->toString();
        $this->connection->insert($table, ['id' => $id, ...$values]);

        return $id;
    }
}
