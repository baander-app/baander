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
use App\Tests\Support\FixtureTables;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ViewingProgressPersistenceTest extends TestCase
{
    private const array CREATED = ['created_at' => '2026-11-28T00:00:00+00:00', 'updated_at' => '2026-11-28T00:00:00+00:00'];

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
        FixtureTables::copy($this->connection, [
            'users', 'libraries', 'videos', 'tv_series', 'tv_episodes', 'movies', 'video_placements', 'video_placement_episode',
            'resume_positions', 'series_viewing_progress', 'watched_marks', 'watched_mark_moves', 'query_change_inbox',
        ]);
        FixtureTables::copyTriggers($this->connection, ['resume_positions', 'series_viewing_progress', 'watched_marks']);
        $this->member = Uuid::v7();
        $this->library = Uuid::v7();
        $this->series = Uuid::v7();
        $this->insert('users', $this->member, ['name' => 'Viewer'] + self::CREATED);
        $this->insert('libraries', $this->library, ['name' => 'Episodes', 'slug' => 'episodes', 'path' => '/media/episodes', 'type' => 'tv_show'] + self::CREATED);
        $this->insert('tv_series', $this->series, ['library_id' => $this->library->toString(), 'folder_path' => 'Series', 'name' => 'Series'] + self::CREATED);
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

    public function testViewingMappingsMatchTheMigratedTables(): void
    {
        // The copies lack the foreign keys to tables outside their list, so the migrated tables themselves are compared.
        $this->connection->executeStatement('SET search_path TO public');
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

    public function testTheContinueWatchingIndexCoversOnlyPlayableAttributedPositionsAsMapped(): void
    {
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

    public function testAcceptedOriginsAndSeriesObservationsKeepManualAndDeviceFences(): void
    {
        [$video, $placement, $episode] = $this->episodeFile();
        $second = $this->episode();
        $this->link($placement, $second);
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

    /** @return array{Uuid, Uuid, Uuid} */
    private function episodeFile(): array
    {
        $video = Uuid::v7();
        $placement = Uuid::v7();
        $episode = $this->episode();
        $this->insert('videos', $video, ['path' => '/media/episodes/' . $video . '.mkv', 'hash' => 'revision-' . $video] + self::CREATED);
        $this->insert('video_placements', $placement, [
            'video_id' => $video->toString(), 'series_id' => $this->series->toString(), 'library_id' => $this->library->toString(),
            'relative_path' => $video . '.mkv', 'created_at' => self::CREATED['created_at'],
        ]);
        $this->link($placement, $episode);
        return [$video, $placement, $episode];
    }

    private function episode(): Uuid
    {
        $id = Uuid::v7();
        $this->insert('tv_episodes', $id, ['series_id' => $this->series->toString(), 'name' => 'Episode']);
        return $id;
    }

    private function link(Uuid $placement, Uuid $episode): void
    {
        $this->connection->insert('video_placement_episode', ['id' => Uuid::v7(), 'placement_id' => $placement, 'episode_id' => $episode, 'sort_order' => 0], ['uuid', 'uuid', 'uuid', 'integer']);
    }

    /** @param array<string, string> $columns */
    private function insert(string $table, Uuid $id, array $columns): void
    {
        $this->connection->insert($table, ['id' => $id->toString(), 'public_id' => new PublicId()->toString()] + $columns);
    }

    /** @return array<string, mixed> */
    private function resume(Uuid $video): array
    {
        return $this->connection->fetchAssociative('SELECT * FROM resume_positions WHERE user_id = ? AND video_id = ?', [$this->member, $video], ['uuid', 'uuid'])
            ?: throw new RuntimeException('Expected a resume row.');
    }
}
