<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Catalog\Application\Intro\IntroAnalysisCapacityExceeded;
use App\Catalog\Infrastructure\Doctrine\DbalOutroAnalysisRuns;
use App\Catalog\Infrastructure\Doctrine\Entity\OutroAnalysisRunEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\OutroAnalysisWindowEntity;
use App\Catalog\Infrastructure\Doctrine\Entity\OutroDecisionEntity;
use App\Catalog\Infrastructure\Doctrine\OutroAnalysisSchemaListener;
use App\Catalog\Infrastructure\Doctrine\Repository\OutroDecisionStore;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Catalog\ArtistImportIdentityRace;
use App\Tests\Support\FixtureTables;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\ORM\Tools\ToolEvents;
use PHPUnit\Framework\TestCase;

final class OutroAnalysisRunsTest extends TestCase
{
    private Connection $connection;
    private Connection $observer;
    private string $schema;
    private Uuid $library;
    private Uuid $season;
    private Uuid $link;
    private Uuid $episode;
    private Uuid $placement;
    private Uuid $video;
    private OutroDecisionStore $decisions;
    private DbalOutroAnalysisRuns $runs;

    protected function setUp(): void
    {
        if (!getenv('OUTBOX_TEST_DATABASE_URL')) {
            self::markTestSkipped('Set OUTBOX_TEST_DATABASE_URL to disposable PostgreSQL.');
        }
        $this->connection = ArtistImportIdentityRace::connect('public');
        $this->schema = 'outro_runs_' . bin2hex(random_bytes(6));
        $this->connection->executeStatement('CREATE SCHEMA ' . $this->schema);
        $this->connection->executeStatement('SET search_path TO ' . $this->schema . ', public');
        $tables = [
            'libraries', 'tv_series', 'tv_seasons', 'tv_episodes', 'videos', 'video_placements', 'video_placement_episode',
            'library_file_index', 'catalog_outro_runs', 'catalog_outro_windows', 'catalog_outro_decisions',
        ];
        FixtureTables::copy($this->connection, $tables);
        FixtureTables::copyTriggers($this->connection, $tables, 'outro_analysis_%');
        $this->library = Uuid::v7();
        $this->season = Uuid::v7();
        $this->episode = Uuid::v7();
        $this->placement = Uuid::v7();
        $this->video = Uuid::v7();
        $this->link = Uuid::v7();
        $series = Uuid::v7()->toString();
        $this->connection->insert('libraries', [
            'id' => $this->library->toString(), 'public_id' => new PublicId()->toString(), 'name' => 'TV', 'slug' => 'tv',
            'path' => '/media/tv', 'type' => 'tv_show', 'created_at' => 'now', 'updated_at' => 'now',
        ]);
        $this->connection->insert('tv_series', [
            'id' => $series, 'public_id' => new PublicId()->toString(), 'library_id' => $this->library->toString(),
            'folder_path' => 'Show', 'name' => 'Show', 'created_at' => 'now', 'updated_at' => 'now',
        ]);
        $this->connection->insert('tv_seasons', ['id' => $this->season->toString(), 'public_id' => new PublicId()->toString(), 'series_id' => $series, 'season_number' => 1]);
        $this->connection->insert('tv_episodes', [
            'id' => $this->episode->toString(), 'public_id' => new PublicId()->toString(), 'season_id' => $this->season->toString(), 'series_id' => $series,
            'episode_number' => 1, 'name' => 'Pilot',
        ]);
        $this->connection->insert('videos', [
            'id' => $this->video->toString(), 'public_id' => new PublicId()->toString(), 'path' => '/media/tv/episode.mkv', 'hash' => 'first-hash',
            'created_at' => 'now', 'updated_at' => 'now',
        ]);
        $this->connection->insert('video_placements', [
            'id' => $this->placement->toString(), 'public_id' => new PublicId()->toString(), 'library_id' => $this->library->toString(), 'series_id' => $series,
            'video_id' => $this->video->toString(), 'relative_path' => 'episode.mkv', 'created_at' => 'now',
        ]);
        $this->connection->insert('video_placement_episode', ['id' => $this->link->toString(), 'placement_id' => $this->placement->toString(), 'episode_id' => $this->episode->toString(), 'sort_order' => 0]);
        $this->connection->insert('library_file_index', [
            'id' => Uuid::v7()->toString(), 'library_id' => $this->library->toString(), 'path' => '/media/tv/episode.mkv', 'hash' => 'first-hash',
            'size' => 100, 'extension' => 'mkv', 'modified_at' => 1, 'discovered_at' => 'now', 'available' => 'true',
        ]);
        $this->observer = ArtistImportIdentityRace::connect($this->schema);
        $this->decisions = new OutroDecisionStore($this->connection);
        $this->runs = new DbalOutroAnalysisRuns($this->connection, $this->decisions);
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

    public function testAPlayableSeasonIsQueuedWithoutIntroOptIn(): void
    {
        self::assertTrue($this->runs->pending());
        $claim = $this->runs->claim();
        self::assertNotNull($claim);
        self::assertSame($this->library->toString(), $claim['library']);
        // The season, its episode, the placement, the link and the indexed file each requested a generation.
        self::assertSame(5, $claim['generation']);
        $this->connection->executeStatement('UPDATE libraries SET intro_analysis_enabled = true');
        $this->connection->executeStatement('UPDATE libraries SET intro_analysis_enabled = false');
        self::assertTrue($this->runs->current($claim));
    }

    public function testAcknowledgedGenerationPublishesPointAndUnknownIndependently(): void
    {
        $claim = $this->runs->claim();
        self::assertNotNull($claim);
        self::assertTrue($this->runs->finish($claim, $this->state(), true, [$this->link->toString() => ['source' => 'chapter', 'startMs' => 80000]]));
        $decision = $this->decisions->find($this->link);
        self::assertNotNull($decision);
        self::assertSame(80000, $decision->startMs);
        self::assertSame($claim['generation'], $decision->generation);
        $this->runs->requestSeason($this->library, $this->season);
        self::assertNull($this->decisions->find($this->link));
        $claim = $this->runs->claim();
        self::assertNotNull($claim);
        self::assertTrue($this->runs->finish($claim, $this->state(), true, [$this->link->toString() => null]));
        $decision = $this->decisions->find($this->link);
        self::assertNotNull($decision);
        self::assertNull($decision->startMs);
    }

    public function testPartialPublicationRemainsHiddenUntilGenerationCompletes(): void
    {
        $claim = $this->runs->claim();
        self::assertNotNull($claim);
        self::assertTrue($this->runs->finish($claim, $this->state(), false, [$this->link->toString() => ['source' => 'chapter', 'startMs' => 80000]]));
        self::assertNull($this->decisions->find($this->link));
        $resumed = $this->runs->claim();
        self::assertNotNull($resumed);
        self::assertTrue($this->runs->finish($resumed, $this->state(), true, []));
        self::assertSame(80000, $this->decisions->find($this->link)?->startMs);
    }

    public function testMutationFencesClaimAndPreviouslyPublishedPoint(): void
    {
        $claim = $this->runs->claim();
        self::assertNotNull($claim);
        self::assertTrue($this->runs->finish($claim, $this->state(), true, [$this->link->toString() => ['source' => 'chapter', 'startMs' => 80000]]));
        self::assertNotNull($this->decisions->find($this->link));
        $this->observer->executeStatement('UPDATE video_placement_episode SET sort_order = 1 WHERE id = :link', ['link' => $this->link->toString()]);
        self::assertNull($this->decisions->find($this->link));
        $fresh = $this->runs->claim();
        self::assertNotNull($fresh);
        $this->observer->executeStatement('UPDATE tv_episodes SET episode_number = 2 WHERE id = :episode', ['episode' => $this->episode->toString()]);
        self::assertFalse($this->runs->current($fresh));
        self::assertFalse($this->runs->finish($fresh, $this->state(), true, [$this->link->toString() => ['source' => 'chapter', 'startMs' => 80000]]));
    }

    public function testDistinctConnectionsCannotClaimTheSameGeneration(): void
    {
        $other = new DbalOutroAnalysisRuns($this->observer, new OutroDecisionStore($this->observer));
        $first = $this->runs->claim();
        self::assertNotNull($first);
        self::assertNull($other->claim());
        $this->connection->executeStatement("UPDATE catalog_outro_runs SET lease_until = clock_timestamp() - interval '1 second'");
        $second = $other->claim();
        self::assertNotNull($second);
        self::assertFalse($this->runs->current($first));
        self::assertFalse($this->runs->finish($first, [], true, []));
        self::assertTrue($other->finish($second, [], true, []));
    }

    public function testReplacementDisablesReadImmediately(): void
    {
        $claim = $this->runs->claim();
        self::assertNotNull($claim);
        self::assertTrue($this->runs->finish($claim, $this->state(), true, [$this->link->toString() => ['source' => 'chapter', 'startMs' => 80000]]));
        $this->observer->executeStatement("UPDATE videos SET hash = 'replacement' WHERE id = :video", ['video' => $this->video->toString()]);
        self::assertNull($this->decisions->find($this->link));
    }

    public function testOutroTablesKeepNativeTimestampPrecisionAndNamedForeignKeys(): void
    {
        $types = $this->connection->fetchFirstColumn(<<<'SQL'
            SELECT format_type(attribute.atttypid, attribute.atttypmod)
            FROM pg_attribute attribute
            WHERE attribute.attrelid = 'public.catalog_outro_runs'::regclass
              AND attribute.attname IN ('lease_until', 'due_at')
            ORDER BY attribute.attname
            SQL);
        self::assertSame(['timestamp with time zone', 'timestamp with time zone'], $types);
        $constraints = $this->connection->fetchFirstColumn(<<<'SQL'
            SELECT conname FROM pg_constraint
            WHERE conrelid IN ('public.catalog_outro_runs'::regclass, 'public.catalog_outro_windows'::regclass, 'public.catalog_outro_decisions'::regclass)
              AND contype = 'f' ORDER BY conname
            SQL);
        self::assertSame([
            'fk_catalog_outro_decisions_library_id_season_id',
            'fk_catalog_outro_decisions_link_id',
            'fk_catalog_outro_runs_library_id',
            'fk_catalog_outro_runs_season_id',
            'fk_catalog_outro_windows_library_id_season_id',
        ], $constraints);
    }

    public function testOutroTablesMatchTheirDoctrineMappings(): void
    {
        // The mappings name unqualified tables, so the comparison runs with public as the current schema.
        $public = ArtistImportIdentityRace::connect('public');
        $manager = ArtistImportIdentityRace::entityManager($public);
        $manager->getEventManager()->addEventListener([ToolEvents::postGenerateSchema], new OutroAnalysisSchemaListener());
        $metadata = array_map($manager->getClassMetadata(...), [
            OutroAnalysisRunEntity::class,
            OutroAnalysisWindowEntity::class,
            OutroDecisionEntity::class,
        ]);
        $expected = new SchemaTool($manager)->getSchemaFromMetadata($metadata);
        $schemaManager = $public->createSchemaManager();
        $comparator = $schemaManager->createComparator();
        foreach (['catalog_outro_runs', 'catalog_outro_windows', 'catalog_outro_decisions'] as $table) {
            $difference = $comparator->compareTables($schemaManager->introspectTable($table), $expected->getTable($table));
            self::assertTrue($difference->isEmpty(), $table . ': ' . implode('; ', $public->getDatabasePlatform()->getAlterTableSQL($difference)));
        }
        $public->close();
    }

    public function testWindowLimitRollsBackPublication(): void
    {
        $claim = $this->runs->claim();
        self::assertNotNull($claim);
        $state = $this->state();
        $state['windows'] = [
            ['key' => str_repeat('a', 32), 'words' => [1]],
            ['key' => str_repeat('b', 32), 'words' => [2]],
        ];
        try {
            $this->runs->finish($claim, $state, true, []);
            self::fail('Two extracted windows exceeded the turn budget.');
        } catch (IntroAnalysisCapacityExceeded) {
            self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM catalog_outro_windows'));
            self::assertTrue($this->runs->current($claim));
        }
    }

    /** @return array<string, mixed> */
    private function state(): array
    {
        return [
            'version' => 'outro-test-v1',
            'hashes' => [$this->link->toString() => 'first-hash'],
            'evidenceHashes' => [$this->link->toString() => str_repeat('c', 16)],
        ];
    }
}
