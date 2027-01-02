<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Tests\Support\Doctrine\PgroongaLeftovers;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * PL/pgSQL keeps the plan of a trigger function's first call in a session. Transition tables have no index, so a nested
 * loop over the old and the new rows of a statement suits one row and reads all rows again for each of many.
 */
final class SeasonMarkingPlanTest extends KernelTestCase
{
    private const int ROWS = 1000;

    /** The first digit of the IDs in each table. */
    private const array KINDS = ['libraries' => 0, 'tv_series' => 1, 'tv_seasons' => 2, 'tv_episodes' => 3, 'videos' => 4, 'video_placements' => 5, 'video_placement_episode' => 6, 'library_file_index' => 7];

    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = self::getContainer()->get('doctrine.dbal.default_connection');
        PgroongaLeftovers::clear($this->connection);
        $stamps = "'2027-01-02 12:00:00+00', '2027-01-02 12:00:00+00'";
        $this->connection->executeStatement("INSERT INTO libraries (id, public_id, name, slug, path, type, intro_analysis_enabled, created_at, updated_at) VALUES ({$this->id('1')}, 'library', 'Serier', 'serier', '/media/serier', 'tv_show', true, {$stamps})");
        foreach ([
            "tv_series (id, public_id, library_id, folder_path, name, created_at, updated_at) SELECT {$this->id('n', 1)}, 'series' || n, {$this->id('1')}, 'Matador ' || n, 'Matador', {$stamps} FROM generate_series(1, 100) n",
            "tv_seasons (id, public_id, series_id, season_number) SELECT {$this->id('n', 2)}, 'season' || n, {$this->id('1 + n % 100', 1)}, n FROM generate_series(1, " . self::ROWS . ') n',
            "tv_episodes (id, public_id, series_id, season_id, episode_number, name) SELECT {$this->id('n', 3)}, 'episode' || n, {$this->id('1 + n % 100', 1)}, {$this->id('n', 2)}, 1, 'Skyggetanten' FROM generate_series(1, " . self::ROWS . ') n',
            "videos (id, public_id, path, hash, created_at, updated_at) SELECT {$this->id('n', 4)}, 'video' || n, n::text, 'hash' || n, {$stamps} FROM generate_series(1, " . self::ROWS . ') n',
            "video_placements (id, public_id, library_id, video_id, series_id, relative_path, created_at) SELECT {$this->id('n', 5)}, 'placement' || n, {$this->id('1')}, {$this->id('n', 4)}, {$this->id('1 + n % 100', 1)}, n || '.mkv', now() FROM generate_series(1, " . self::ROWS . ') n',
            "video_placement_episode (id, placement_id, episode_id, sort_order) SELECT {$this->id('n', 6)}, {$this->id('n', 5)}, {$this->id('n', 3)}, 0 FROM generate_series(1, " . self::ROWS . ') n',
            "library_file_index (id, library_id, path, hash, size, extension, modified_at, discovered_at) SELECT {$this->id('n', 7)}, {$this->id('1')}, '/media/serier/' || n || '.mkv', 'hash' || n, 1, 'mkv', 0, now() FROM generate_series(1, " . self::ROWS . ') n',
        ] as $rows) {
            // Other tests leave statistics that take the tables for empty, and each insert runs the triggers under test.
            $this->connection->executeStatement('INSERT INTO ' . $rows);
            $this->connection->executeStatement('ANALYZE ' . strstr($rows, ' ', true));
        }
        $this->connection->executeStatement("SET LOCAL work_mem = '64kB'");
        // A wrong plan reads for minutes, the right one for less than a second.
        $this->connection->executeStatement("SET LOCAL statement_timeout = '60s'");
    }

    /** @return iterable<string, array{string}> */
    public static function changes(): iterable
    {
        yield 'seasons' => ['tv_seasons SET season_number = season_number + 5000'];
        yield 'episodes' => ['tv_episodes SET retired = NOT retired'];
        yield 'placements' => ["video_placements SET relative_path = 'new ' || relative_path"];
        yield 'links' => ['video_placement_episode SET sort_order = sort_order + 1'];
        yield 'files' => ['library_file_index SET available = NOT available'];
    }

    #[DataProvider('changes')]
    public function testAStatementWithManyRowsReadsThemAFewTimesAlsoAfterOneWithASingleRow(string $change): void
    {
        $this->connection->executeStatement("CREATE FUNCTION pg_temp.change_all() RETURNS void LANGUAGE sql AS \$\$ UPDATE {$change} \$\$");

        foreach (['a new session' => '', 'after a single row' => "UPDATE {$change} WHERE id = {$this->id('1', self::KINDS[strstr($change, ' ', true)])}"] as $when => $before) {
            $this->connection->executeStatement('DISCARD PLANS');
            if ($before !== '') {
                self::assertSame(1, $this->connection->executeStatement($before));
            }
            // Only a statement in a function counts what its triggers read.
            $plan = json_decode((string) $this->connection->fetchOne('EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON) SELECT pg_temp.change_all()'), true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($plan);
            ['Temp Read Blocks' => $read, 'Temp Written Blocks' => $written] = $plan[0]['Plan'];

            self::assertGreaterThan(0, $written, 'The rows of the statement have to exceed work_mem, or their reads are not counted.');
            self::assertLessThan(10 * $written, $read, $when);
        }
    }

    /** As in the first import of a library, or after its database was restored. */
    #[DataProvider('changes')]
    public function testWithoutStatisticsAStatementDoesNotReadAllSeasonsForEachRow(string $change): void
    {
        $tables = "(tablename LIKE 'tv\_%' OR tablename IN ('libraries', 'videos', 'video_placements', 'video_placement_episode', 'library_file_index'))";
        $this->connection->executeStatement("SELECT pg_clear_attribute_stats(CAST(schemaname AS text), CAST(tablename AS text), CAST(attname AS text), inherited) FROM pg_stats WHERE {$tables}");
        $this->connection->executeStatement("SELECT pg_clear_relation_stats(CAST(schemaname AS text), CAST(tablename AS text)) FROM pg_tables WHERE {$tables}");
        $this->connection->executeStatement('DISCARD PLANS');
        $read = $this->seasonsRead();

        $id = $this->id('n', self::KINDS[strstr($change, ' ', true)]);
        self::assertSame(100, $this->connection->executeStatement("UPDATE {$change} WHERE id IN (SELECT {$id} FROM generate_series(1, 100) n)"));

        self::assertLessThan(10 * self::ROWS, $this->seasonsRead() - $read);
    }

    private function seasonsRead(): int
    {
        return (int) $this->connection->fetchOne("SELECT sum(pg_stat_get_xact_tuples_returned(relation)) FROM (SELECT indexrelid FROM pg_index WHERE indrelid = CAST('tv_seasons' AS regclass) UNION ALL SELECT CAST('tv_seasons' AS regclass)) relations (relation)");
    }

    /** @param string $number an SQL expression, unique for the kind */
    private function id(string $number, int $kind = 0): string
    {
        return "CAST('{$kind}0000000-0000-4000-8000-' || lpad(CAST({$number} AS text), 12, '0') AS uuid)";
    }
}
