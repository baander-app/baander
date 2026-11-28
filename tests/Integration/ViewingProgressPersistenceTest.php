<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Activity\Application\DTO\EpisodeAdvanceProgress as Advance;
use App\Activity\Application\DTO\WatchedMarkVideoMove;
use App\Activity\Infrastructure\Doctrine\WatchedMarkMove;
use App\Activity\Domain\Model\ViewingOrigin;
use App\Activity\Infrastructure\Doctrine\EpisodeAdvanceProgress;
use App\Activity\Infrastructure\Doctrine\Repository\ResumePositionRepository;
use App\Activity\Infrastructure\Doctrine\Repository\WatchedMarkRepository;
use App\Activity\Infrastructure\Doctrine\SeriesViewingProgress;
use App\Catalog\Application\Dto\WatchableTarget;
use App\Catalog\Application\Dto\WatchableVideo;
use App\Catalog\Application\Port\WatchableTitlePortInterface;
use App\Activity\Infrastructure\Doctrine\Entity\ResumePositionEntity;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\ORM\Tools\ToolEvents;
use App\Activity\Infrastructure\Doctrine\ActivityForeignKeys;
use App\Activity\Infrastructure\Doctrine\Entity\SeriesViewingProgressEntity;
use App\Shared\Infrastructure\Doctrine\EventListener\ForeignKeyDeclarationSchemaListener;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Tests\Fixtures\Catalog\ArtistImportIdentityRace;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use DoctrineMigrations\Version20261128122300;
use DoctrineMigrations\Version20261128140000;
use DoctrineMigrations\Version20261128160000;
use DoctrineMigrations\Version20261128230000;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;

require_once dirname(__DIR__, 2) . '/migrations/Version20261128122300.php';
require_once dirname(__DIR__, 2) . '/migrations/Version20261128140000.php';
require_once dirname(__DIR__, 2) . '/migrations/Version20261128160000.php';
require_once dirname(__DIR__, 2) . '/migrations/Version20261128230000.php';

final class ViewingProgressPersistenceTest extends TestCase
{
    private Connection $connection;
    private string $schema;
    private Uuid $member;
    private Uuid $series;
    private Uuid $library;
    private DateTimeImmutable $now;

    protected function setUp(): void
    {
        if (!getenv('OUTBOX_TEST_DATABASE_URL')) {
            self::markTestSkipped('Set OUTBOX_TEST_DATABASE_URL to migrated disposable PostgreSQL.');
        }
        $this->schema = 'viewing_progress_' . bin2hex(random_bytes(8));
        $this->connection = ArtistImportIdentityRace::connect('public');
        $this->connection->executeStatement('CREATE SCHEMA ' . $this->schema);
        $this->connection->executeStatement('SET search_path TO ' . $this->schema . ', public');
        foreach ([
            'users' => 'id UUID PRIMARY KEY',
            'videos' => 'id UUID PRIMARY KEY, hash TEXT NOT NULL',
            'libraries' => 'id UUID PRIMARY KEY, path TEXT NOT NULL',
            'library_file_index' => 'id UUID PRIMARY KEY, library_id UUID NOT NULL, path TEXT NOT NULL, hash TEXT NOT NULL, available BOOLEAN NOT NULL',
            'tv_series' => 'id UUID PRIMARY KEY, library_id UUID NOT NULL',
            'tv_episodes' => 'id UUID PRIMARY KEY, series_id UUID NOT NULL, retired BOOLEAN NOT NULL DEFAULT FALSE',
            'movies' => 'id UUID PRIMARY KEY, library_id UUID NOT NULL',
            'video_placements' => 'id UUID PRIMARY KEY, video_id UUID NOT NULL, series_id UUID, movie_id UUID, library_id UUID NOT NULL, extra_kind TEXT, relative_path TEXT NOT NULL',
            'video_placement_episode' => 'id UUID PRIMARY KEY, placement_id UUID NOT NULL, episode_id UUID NOT NULL',
        ] as $table => $columns) {
            $this->connection->executeStatement('CREATE TABLE ' . $table . ' (' . $columns . ')');
        }
        ArtistImportIdentityRace::copyTableWithoutPgroonga($this->connection, 'query_change_inbox');
        $this->migrate(new Version20261128122300($this->connection, new NullLogger()));
        $this->migrate(new Version20261128140000($this->connection, new NullLogger()));
        $this->migrate(new Version20261128160000($this->connection, new NullLogger()));
        $this->member = Uuid::v7();
        $this->library = Uuid::v7();
        $this->series = Uuid::v7();
        $this->connection->insert('users', ['id' => $this->member], ['uuid']);
        $this->connection->insert('libraries', ['id' => $this->library, 'path' => '/media/episodes'], ['uuid', 'string']);
        $this->connection->insert('tv_series', ['id' => $this->series, 'library_id' => $this->library], ['uuid', 'uuid']);
        $this->now = new DateTimeImmutable('2026-11-28T22:01:02.123456+00:00');
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) {
            while ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            $this->connection->executeStatement('DROP SCHEMA IF EXISTS ' . $this->schema . ' CASCADE');
            $this->connection->close();
        }
    }

    public function testViewingMappingsPreserveTheMigratedForeignKeys(): void
    {
        $this->migrate(new Version20261128230000($this->connection, new NullLogger()));
        $manager = ArtistImportIdentityRace::entityManager($this->connection);
        $manager->getEventManager()->addEventListener(
            [ToolEvents::postGenerateSchema],
            new ForeignKeyDeclarationSchemaListener([new ActivityForeignKeys()]),
        );
        $mapped = new SchemaTool($manager)->getSchemaFromMetadata([
            $manager->getClassMetadata(ResumePositionEntity::class),
            $manager->getClassMetadata(SeriesViewingProgressEntity::class),
        ]);
        $catalog = $this->connection->createSchemaManager();
        foreach (['resume_positions', 'series_viewing_progress'] as $name) {
            $actual = $catalog->introspectTable($name);
            $expected = $mapped->getTable($name);
            $diff = $catalog->createComparator()->compareTables($actual, $expected);
            self::assertTrue($diff->isEmpty(), implode("\n", $this->connection->getDatabasePlatform()->getAlterTableSQL($diff)));
            foreach ($actual->getForeignKeys() as $key) {
                $declared = $expected->getForeignKey($key->getName());
                self::assertSame($key->getLocalColumns(), $declared->getLocalColumns());
                self::assertSame($key->getForeignTableName(), $declared->getForeignTableName());
                self::assertSame($key->getForeignColumns(), $declared->getForeignColumns());
                self::assertSame($key->onDelete(), $declared->onDelete());
            }
        }
    }

    public function testUpgradeRecoversOnlyUniqueOriginsAndPreservesHistoryAndFences(): void
    {
        [$video, $placement, $episode] = $this->episodeFile();
        [$sharedVideo, $sharedPlacement] = $this->episodeFile();
        $second = $this->episode();
        $this->link($sharedPlacement, $second);
        foreach ([$video, $sharedVideo] as $id) {
            $this->connection->insert('resume_positions', [
                'id' => Uuid::v7(), 'user_id' => $this->member, 'video_id' => $id,
                'position_seconds' => 44.0, 'reported_at' => $this->now,
                'last_played_at' => $this->now, 'protected_through_at' => $this->now,
            ], ['uuid', 'uuid', 'uuid', 'float', 'datetime_immutable', 'datetime_immutable', 'datetime_immutable']);
        }
        $this->migrate(new Version20261128230000($this->connection, new NullLogger()));
        $known = $this->resume($video);
        self::assertSame($episode->toString(), $known['origin_episode_id']);
        self::assertSame($placement->toString(), $known['origin_placement_id']);
        self::assertSame(44.0, (float) $known['position_seconds']);
        self::assertEquals($this->now, new DateTimeImmutable($known['protected_through_at']));
        self::assertNull($this->resume($sharedVideo)['origin_placement_id']);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM series_viewing_progress'));
        self::assertSame(3, (int) $this->connection->fetchOne("SELECT count(*) FROM pg_trigger WHERE tgrelid = 'series_viewing_progress'::regclass AND NOT tgisinternal"));
        self::assertSame('timestamp with time zone', $this->connection->fetchOne("SELECT format_type(atttypid, atttypmod) FROM pg_attribute WHERE attrelid = 'series_viewing_progress'::regclass AND attname = 'last_played_at'"));
        self::assertSame(3, (int) $this->connection->fetchOne("SELECT count(*) FROM pg_constraint WHERE conrelid = 'series_viewing_progress'::regclass AND contype = 'f'"));
        $index = $this->connection->fetchOne("SELECT pg_get_indexdef(indexrelid) FROM pg_index WHERE indrelid = 'resume_positions'::regclass AND indexrelid = 'idx_resume_positions_user_id_last_played_at_video_id'::regclass");
        self::assertIsString($index);
        self::assertStringContainsString('USING btree (user_id, last_played_at, video_id)', $index);
        self::assertStringContainsString('position_seconds > (0)::double precision', $index);
        self::assertStringContainsString('origin_placement_id IS NOT NULL', $index);
        self::assertStringContainsString('last_played_at IS NOT NULL', $index);
        $manager = ArtistImportIdentityRace::entityManager($this->connection);
        $mapped = new SchemaTool($manager)->getSchemaFromMetadata([$manager->getClassMetadata(ResumePositionEntity::class)])
            ->getTable('resume_positions')->getIndex('idx_resume_positions_user_id_last_played_at_video_id');
        self::assertSame(['user_id', 'last_played_at', 'video_id'], $mapped->getColumns());
        self::assertSame($mapped->getOption('where'), $this->connection->fetchOne("SELECT pg_get_expr(indpred, indrelid) FROM pg_index WHERE indexrelid = 'idx_resume_positions_user_id_last_played_at_video_id'::regclass"));
    }

    public function testUpgradeExcludesUnavailableAndReplacedPlacementsBeforeAttribution(): void
    {
        [$video, $placement, $episode] = $this->episodeFile();
        foreach ([false, true] as $available) {
            $alternative = Uuid::v7();
            $library = Uuid::v7();
            $series = Uuid::v7();
            $otherEpisode = Uuid::v7();
            $root = '/media/alternative-' . $library;
            $path = 'alternative-' . $alternative . '.mkv';
            $this->connection->insert('libraries', ['id' => $library, 'path' => $root], ['uuid', 'string']);
            $this->connection->insert('tv_series', ['id' => $series, 'library_id' => $library], ['uuid', 'uuid']);
            $this->connection->insert('tv_episodes', ['id' => $otherEpisode, 'series_id' => $series], ['uuid', 'uuid']);
            $this->connection->insert('video_placements', [
                'id' => $alternative, 'video_id' => $video, 'series_id' => $series,
                'library_id' => $library, 'relative_path' => $path,
            ], ['uuid', 'uuid', 'uuid', 'uuid', 'string']);
            $this->link($alternative, $otherEpisode);
            $this->connection->insert('library_file_index', [
                'id' => Uuid::v7(), 'library_id' => $library, 'path' => $root . '/' . $path,
                'hash' => $available ? 'replaced-revision' : 'revision-' . $video, 'available' => $available,
            ], ['uuid', 'uuid', 'string', 'string', 'boolean']);
        }
        $this->connection->insert('resume_positions', [
            'id' => Uuid::v7(), 'user_id' => $this->member, 'video_id' => $video,
            'position_seconds' => 44.0, 'reported_at' => $this->now, 'last_played_at' => $this->now,
        ], ['uuid', 'uuid', 'uuid', 'float', 'datetime_immutable', 'datetime_immutable']);
        $this->migrate(new Version20261128230000($this->connection, new NullLogger()));
        self::assertSame($placement->toString(), $this->resume($video)['origin_placement_id']);
        self::assertSame($episode->toString(), $this->resume($video)['origin_episode_id']);
        self::assertSame(44.0, (float) $this->resume($video)['position_seconds']);
    }

    public function testLegacyManualClearAndCompletionCannotBeDistinguishedFromTimestamps(): void
    {
        [$firstVideo, , $firstEpisode] = $this->episodeFile();
        [$secondVideo, , $secondEpisode] = $this->episodeFile();
        foreach ([[$firstVideo, $firstEpisode], [$secondVideo, $secondEpisode]] as [$video, $episode]) {
            $this->connection->insert('resume_positions', [
                'id' => Uuid::v7(), 'user_id' => $this->member, 'video_id' => $video,
                'position_seconds' => null, 'reported_at' => $this->now,
                'last_played_at' => $this->now, 'protected_through_at' => $this->now,
            ], ['uuid', 'uuid', 'uuid', 'float', 'datetime_immutable', 'datetime_immutable', 'datetime_immutable']);
            $this->connection->insert('watched_marks', [
                'id' => Uuid::v7(), 'user_id' => $this->member,
                'episode_id' => $episode, 'watched_at' => $this->now,
            ], ['uuid', 'uuid', 'uuid', 'datetime_immutable']);
        }
        $this->migrate(new Version20261128230000($this->connection, new NullLogger()));
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM series_viewing_progress'));
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT count(*) FROM watched_marks'));
        self::assertNull($this->resume($firstVideo)['position_seconds']);
        self::assertNull($this->resume($secondVideo)['position_seconds']);
        self::assertEquals($this->now, new DateTimeImmutable($this->resume($firstVideo)['protected_through_at']));
        self::assertEquals($this->now, new DateTimeImmutable($this->resume($secondVideo)['protected_through_at']));
    }

    public function testAcceptedOriginsAndSeriesObservationsKeepManualAndDeviceFences(): void
    {
        [$video, $placement, $episode] = $this->episodeFile();
        $second = $this->episode();
        $this->link($placement, $second);
        $this->migrate(new Version20261128230000($this->connection, new NullLogger()));
        $positions = new ResumePositionRepository($this->connection);
        $series = new SeriesViewingProgress($this->connection);
        $this->connection->beginTransaction();
        self::assertTrue($positions->record($this->member, $video, 44, $this->now, true, origin: new ViewingOrigin($placement, $episode)));
        $series->recordPlayback($this->member, $this->series, $this->now, $episode);
        $later = $this->now->modify('+2 seconds');
        $series->recordPlayback($this->member, $this->series, $later);
        $series->recordPlayback($this->member, $this->series, $this->now->modify('+1 second'), $second);
        $state = $this->connection->fetchAssociative('SELECT * FROM series_viewing_progress');
        self::assertIsArray($state);
        self::assertSame($episode->toString(), $state['completed_episode_id']);
        self::assertEquals($later, new DateTimeImmutable($state['last_played_at']));
        $positions->clear($this->member, [$video], $later);
        self::assertFalse($positions->record($this->member, $video, 60, $this->now, true, 20, new ViewingOrigin($placement, $second)));
        self::assertSame($episode->toString(), $this->resume($video)['origin_episode_id']);
        self::assertNull($this->resume($video)['position_seconds']);
        $this->connection->commit();
        $observer = ArtistImportIdentityRace::connect($this->schema);
        try {
            $this->connection->beginTransaction();
            $series->recordPlayback($this->member, $this->series, $later->modify('+1 second'), $second);
            self::assertSame($episode->toString(), $observer->fetchOne('SELECT completed_episode_id FROM series_viewing_progress'));
            $this->connection->rollBack();
            self::assertSame($episode->toString(), $observer->fetchOne('SELECT completed_episode_id FROM series_viewing_progress'));
        } finally {
            $observer->close();
        }
    }

    public function testSharedFileAcknowledgementMarksOnlyDepartingEpisodeAndRetainsTargetCursor(): void
    {
        [$video, $placement, $episode] = $this->episodeFile();
        $second = $this->episode();
        $this->link($placement, $second);
        $this->migrate(new Version20261128230000($this->connection, new NullLogger()));
        $sourcePublic = new PublicId();
        $targetPublic = new PublicId();
        $videoPublic = new PublicId();
        $titles = $this->createStub(WatchableTitlePortInterface::class);
        $titles->method('forProgress')->willReturnCallback(fn (Uuid $member, PublicId $file, string $kind, PublicId $title): WatchableVideo => new WatchableVideo(
            $video, 1000, [new WatchableTarget('episode', $episode), new WatchableTarget('episode', $second)],
            $placement, $title->equals($sourcePublic) ? $episode : $second, null, $this->series, $second,
        ));
        $positions = new ResumePositionRepository($this->connection);
        $marks = new WatchedMarkRepository($this->connection, ArtistImportIdentityRace::entityManager($this->connection));
        $advance = new EpisodeAdvanceProgress($this->connection, $titles, $positions, $marks, new SeriesViewingProgress($this->connection));
        $this->connection->beginTransaction();
        self::assertTrue($positions->record($this->member, $video, 440, $this->now->modify('-1 second'), true, origin: new ViewingOrigin($placement, $episode)));
        $advance->acknowledge(new Advance($this->member, $videoPublic, $sourcePublic, $videoPublic, $targetPublic, $this->now, 450));
        self::assertSame(450.0, (float) $this->resume($video)['position_seconds']);
        self::assertSame($second->toString(), $this->resume($video)['origin_episode_id']);
        self::assertSame([$episode->toString()], $this->connection->fetchFirstColumn('SELECT episode_id FROM watched_marks'));
        self::assertFalse($positions->record($this->member, $video, 460, $this->now, true, origin: new ViewingOrigin($placement, $episode)));
        $this->connection->commit();
        self::assertSame($episode->toString(), $this->connection->fetchOne('SELECT completed_episode_id FROM series_viewing_progress'));
    }

    public function testReassignmentMovesUnambiguousOriginsAndAnchorsAndClearsAmbiguity(): void
    {
        [$video, $placement, $episode] = $this->episodeFile();
        $second = $this->episode();
        $third = $this->episode();
        $this->migrate(new Version20261128230000($this->connection, new NullLogger()));
        $positions = new ResumePositionRepository($this->connection);
        $series = new SeriesViewingProgress($this->connection);
        $mover = new WatchedMarkMove($this->connection, new WatchedMarkRepository($this->connection, ArtistImportIdentityRace::entityManager($this->connection)));
        $this->connection->beginTransaction();
        self::assertTrue($positions->record($this->member, $video, 44, $this->now, true, origin: new ViewingOrigin($placement, $episode)));
        $series->recordPlayback($this->member, $this->series, $this->now, $episode);
        $this->connection->executeStatement('DELETE FROM video_placement_episode WHERE placement_id = ?', [$placement], ['uuid']);
        $this->link($placement, $second);
        $operation = Uuid::v7();
        $mover->move($operation, [new WatchedMarkVideoMove($video, [$episode], [$second])], []);
        $mover->move($operation, [new WatchedMarkVideoMove($video, [$episode], [$second])], []);
        self::assertSame($second->toString(), $this->resume($video)['origin_episode_id']);
        self::assertSame($second->toString(), $this->connection->fetchOne('SELECT completed_episode_id FROM series_viewing_progress'));
        self::assertSame(44.0, (float) $this->resume($video)['position_seconds']);
        $this->connection->executeStatement('DELETE FROM video_placement_episode WHERE placement_id = ?', [$placement], ['uuid']);
        $this->link($placement, $episode);
        $this->link($placement, $third);
        $mover->move(Uuid::v7(), [new WatchedMarkVideoMove($video, [$second], [$episode, $third])], []);
        self::assertNull($this->resume($video)['origin_episode_id']);
        self::assertNull($this->resume($video)['origin_placement_id']);
        self::assertNull($this->connection->fetchOne('SELECT completed_episode_id FROM series_viewing_progress'));
        self::assertSame(44.0, (float) $this->resume($video)['position_seconds']);
        $this->connection->commit();
    }

    private function migrate(AbstractMigration $migration): void
    {
        $migration->up(new Schema());
        $this->connection->transactional(static function (Connection $connection) use ($migration): void {
            foreach ($migration->getSql() as $query) {
                $connection->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
            }
        });
    }

    /** @return array{Uuid, Uuid, Uuid} */
    private function episodeFile(): array
    {
        $video = Uuid::v7();
        $placement = Uuid::v7();
        $episode = $this->episode();
        $this->connection->insert('videos', ['id' => $video, 'hash' => 'revision-' . $video], ['uuid', 'string']);
        $this->connection->insert('video_placements', [
            'id' => $placement, 'video_id' => $video, 'series_id' => $this->series, 'library_id' => $this->library, 'relative_path' => $video . '.mkv',
        ], ['uuid', 'uuid', 'uuid', 'uuid', 'string']);
        $this->connection->insert('library_file_index', [
            'id' => Uuid::v7(), 'library_id' => $this->library, 'path' => '/media/episodes/' . $video . '.mkv',
            'hash' => 'revision-' . $video, 'available' => true,
        ], ['uuid', 'uuid', 'string', 'string', 'boolean']);
        $this->link($placement, $episode);
        return [$video, $placement, $episode];
    }

    private function episode(): Uuid
    {
        $id = Uuid::v7();
        $this->connection->insert('tv_episodes', ['id' => $id, 'series_id' => $this->series], ['uuid', 'uuid']);
        return $id;
    }

    private function link(Uuid $placement, Uuid $episode): void
    {
        $this->connection->insert('video_placement_episode', ['id' => Uuid::v7(), 'placement_id' => $placement, 'episode_id' => $episode], ['uuid', 'uuid', 'uuid']);
    }

    /** @return array<string, mixed> */
    private function resume(Uuid $video): array
    {
        return $this->connection->fetchAssociative('SELECT * FROM resume_positions WHERE user_id = ? AND video_id = ?', [$this->member, $video], ['uuid', 'uuid'])
            ?: throw new RuntimeException('Expected a resume row.');
    }
}
