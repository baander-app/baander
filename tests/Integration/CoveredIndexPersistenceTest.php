<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Tests\Support\Doctrine\PgroongaLeftovers;
use PHPUnit\Framework\TestCase;

/**
 * Wider indexes cover lookups on their leading columns.
 */
final class CoveredIndexPersistenceTest extends TestCase
{
    use OwnershipPersistenceHarness;

    private const ID = '00000000-0000-4000-8000-000000000000';

    /** Dropped index => [table, lookup predicate on its columns, index that serves the lookup instead]. */
    private const COVERED = [
        'idx_artist_album_artist_id' => ['artist_album', 'artist_id = :id', 'uniq_artist_album_artist_id_album_id_role'],
        'idx_artist_song_artist_id' => ['artist_song', 'artist_id = :id', 'uniq_artist_song_artist_id_song_id_role'],
        'idx_genre_album_genre_id' => ['genre_album', 'genre_id = :id', 'uniq_genre_album_genre_id_album_id'],
        'idx_genre_movie_genre_id' => ['genre_movie', 'genre_id = :id', 'uniq_genre_movie_genre_id_movie_id'],
        'idx_job_monitors_status' => ['job_monitors', 'status = :text', 'idx_job_monitors_status_created_at'],
        'idx_party_participants_user_id' => ['party_participants', 'user_id = :id', 'uniq_party_participants_user_id_session_id'],
        'idx_playlist_song_playlist_id' => ['playlist_song', 'playlist_id = :id', 'uniq_playlist_song_playlist_id_song_id'],
        'idx_recommendations_source_type_source_id' => ['recommendations', 'source_type = :text AND source_id = :text', 'uniq_recommendations_source_target_name_user_id'],
        'idx_songs_title' => ['songs', 'title = :text', 'idx_songs_title_id'],
        'idx_starred_stations_user_id' => ['starred_stations', 'user_id = :id', 'uniq_starred_stations_user_id_station_id'],
        'idx_user_favorites_user_id' => ['user_favorites', 'user_id = :id', 'uniq_user_favorites_user_id_entity_type_entity_public_id'],
    ];

    public function testSchemaComparisonIsCleanForTheAffectedTables(): void
    {
        array_unique([...array_column(self::COVERED, 0), 'transcode_jobs']) |> array_values(...) |> $this->assertSchemaComparisonIsClean(...);
    }

    public function testTheWiderIndexesAloneServeTheDroppedIndexLookups(): void
    {
        $connection = $this->manager->getConnection();
        $indexes = $this->indexes();
        foreach (self::COVERED as $dropped => [$table, $predicate, $covering]) {
            self::assertArrayNotHasKey($dropped, $indexes);
            self::assertArrayHasKey($covering, $indexes, $dropped);
        }

        // Equality on the dropped index's columns, as in owner lookups and foreign-key cascades, uses the wider index.
        // Analyzing first puts the tables in the state that once failed in the full suite: a near-empty table
        // with fresh statistics. PGroonga estimates a scan of its whole index at zero cost, so on such a table
        // the planner prefers an unqualified PGroonga bitmap or index-only scan with a filter over any B-tree
        // lookup. Only an index scan with an index condition shows that the wider index serves the predicate.
        // ANALYZE of songs also runs PGroonga's cleanup of objects that dropped indexes left behind. Clearing them
        // first, with every PGroonga table held against autovacuum until this test's transaction ends, leaves that
        // cleanup nothing to collide with another cleanup over.
        PgroongaLeftovers::clear($connection);
        foreach (array_unique(array_column(self::COVERED, 0)) as $table) {
            $connection->executeStatement('ANALYZE ' . $table);
        }
        $connection->executeStatement('SET LOCAL enable_seqscan = off');
        $connection->executeStatement('SET LOCAL enable_bitmapscan = off');
        $connection->executeStatement('SET LOCAL enable_indexonlyscan = off');
        foreach (self::COVERED as $dropped => [$table, $predicate, $covering]) {
            $parameters = array_filter(
                ['id' => self::ID, 'text' => 'covered-index-probe'],
                static fn (string $name): bool => str_contains($predicate, ':' . $name),
                ARRAY_FILTER_USE_KEY,
            );
            $explain = sprintf('EXPLAIN (COSTS OFF) SELECT 1 FROM %s WHERE %s', $table, $predicate);
            $plan = implode("\n", $connection->fetchFirstColumn($explain, $parameters));
            self::assertStringContainsString('Index Scan using ' . $covering . ' on ' . $table, $plan, $dropped);
            self::assertStringContainsString('Index Cond:', $plan, $dropped);
        }
    }

    public function testVideoJobLookupsUseIndexesLeadingWithOwnerAndVideo(): void
    {
        $connection = $this->manager->getConnection();
        $table = $connection->createSchemaManager()->introspectTable('transcode_jobs');
        $owned = 'uniq_transcode_jobs_owner_user_id_video_id_quality_tier_name';
        $video = 'idx_transcode_jobs_video_id';
        self::assertFalse($table->hasIndex('uniq_transcode_jobs_video_id_quality_tier_name'));
        // Copy presentations made the job identity per presentation and request; the owner and video
        // columns still lead, so owner lookups keep using this index.
        self::assertSame(
            ['owner_user_id', 'video_id', 'quality_tier_name', 'presentation_key', 'request_id'],
            $table->getIndex($owned)->getColumns(),
        );
        self::assertSame(['video_id'], $table->getIndex($video)->getColumns());

        // Both B-tree indexes can serve a video_id condition, the unique one by scanning all its entries.
        // On an empty table those scans cost the same and the planner keeps whichever index it saw
        // first, which is the one with the highest OID; only populated statistics make the choice a costed one.
        $owner = $this->createUser();
        $videos = array_map(fn (): string => $this->createVideo()->toString(), range(1, 8));
        $connection->executeStatement(<<<'SQL'
            INSERT INTO transcode_jobs (id, public_id, video_id, owner_user_id, quality_tier_name, request_id, created_at, updated_at)
            SELECT gen_random_uuid(), 'covered-index-probe-' || n, (:videos::uuid[])[1 + n % 8], :owner, '1080p', 'covered-index-probe-' || n, now(), now()
            FROM generate_series(1, 320) AS n
            SQL, ['videos' => '{' . implode(',', $videos) . '}', 'owner' => $owner->toString()]);

        $connection->executeStatement('ANALYZE transcode_jobs');
        $connection->executeStatement('SET LOCAL enable_seqscan = off');
        $connection->executeStatement('SET LOCAL enable_bitmapscan = off');
        $connection->executeStatement('SET LOCAL enable_indexonlyscan = off');
        foreach ([
            ['owner_user_id = :id', $owned],
            ['video_id = :id', $video],
        ] as [$predicate, $index]) {
            $plan = implode("\n", $connection->fetchFirstColumn(
                'EXPLAIN (COSTS OFF) SELECT 1 FROM transcode_jobs WHERE ' . $predicate,
                ['id' => self::ID],
            ));
            self::assertStringContainsString('Index Scan using ' . $index . ' on transcode_jobs', $plan, $predicate);
            self::assertStringContainsString('Index Cond:', $plan, $predicate);
        }
    }

    /** @return array<string, string> index name => definition, for the affected tables */
    private function indexes(): array
    {
        $tables = array_column(self::COVERED, 0) |> array_unique(...) |> array_values(...);

        $indexes = $this->manager->getConnection()->fetchAllKeyValue(
            'SELECT indexname, indexdef FROM pg_indexes WHERE schemaname = current_schema() AND tablename = ANY (:tables::text[])',
            ['tables' => '{' . implode(',', $tables) . '}'],
        );
        ksort($indexes);

        return $indexes;
    }
}
