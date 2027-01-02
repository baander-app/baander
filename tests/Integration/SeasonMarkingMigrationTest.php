<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use DoctrineMigrations\Version20270101170000;
use DoctrineMigrations\Version20270102070000;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The triggers that mark seasons for the analysis of intros and outros mark the same ones as before the migrations that
 * find them by the keys of the changed rows, once for a statement. Each change runs with the present triggers and with
 * those before each migration, on the same rows, with seasons that have no run yet and with seasons that have one.
 */
final class SeasonMarkingMigrationTest extends KernelTestCase
{
    private Connection $connection;

    /** @var array<string, string> the IDs by the names that the changes use */
    private array $ids = [];

    protected function setUp(): void
    {
        $this->connection = self::getContainer()->get('doctrine.dbal.default_connection');
        // "off" has its analysis of intros switched off, which does not concern outros.
        foreach (['home' => 'true', 'attic' => 'true', 'off' => 'false'] as $library => $introAnalysis) {
            $this->insert($library, 'libraries', ['name' => $library, 'slug' => $library, 'path' => "/media/{$library}", 'type' => 'tv_show', 'filesystem_type' => 'local', 'intro_analysis_enabled' => $introAnalysis]);
        }
        foreach (['matador' => 'home', 'krøniken' => 'home', 'huset' => 'attic', 'taxa' => 'off'] as $series => $library) {
            $this->insert($series, 'tv_series', ['library_id' => $this->ids[$library], 'folder_path' => $series, 'name' => $series]);
        }
        foreach (['m1' => 'matador', 'm2' => 'matador', 'k1' => 'krøniken', 'h1' => 'huset', 't1' => 'taxa'] as $season => $series) {
            $this->insert($season, 'tv_seasons', ['series_id' => $this->ids[$series], 'season_number' => (int) $season[1]]);
            $library = $this->connection->fetchOne('SELECT library_id FROM tv_series WHERE id = ?', [$this->ids[$series]]);
            foreach ([1, 2] as $number) {
                $name = "{$season}e{$number}";
                $this->insert($name, 'tv_episodes', ['series_id' => $this->ids[$series], 'season_id' => $this->ids[$season], 'episode_number' => $number, 'name' => $name]);
                $this->insert("{$name} video", 'videos', ['path' => $name, 'hash' => "hash {$name}"]);
                $this->insert("{$name} file", 'video_placements', ['library_id' => $library, 'video_id' => $this->ids["{$name} video"], 'series_id' => $this->ids[$series], 'relative_path' => "{$name}.mkv"]);
                $this->insert("{$name} link", 'video_placement_episode', ['placement_id' => $this->ids["{$name} file"], 'episode_id' => $this->ids[$name], 'sort_order' => 0]);
                $path = $this->connection->fetchOne('SELECT path FROM libraries WHERE id = ?', [$library]);
                $this->insert("{$name} index", 'library_file_index', ['library_id' => $library, 'path' => "{$path}/{$name}.mkv", 'hash' => "hash {$name}", 'size' => 1, 'extension' => 'mkv', 'modified_at' => 0]);
            }
        }
        // One file that has the last episode of a season and the first one of the next.
        $this->insert('double', 'video_placement_episode', ['placement_id' => $this->ids['m1e2 file'], 'episode_id' => $this->ids['m2e1'], 'sort_order' => 1]);
    }

    /** @return iterable<string, array{string, list<string>, list<string>}> a change with {names} for IDs, and the seasons it marks for intros and outros */
    public static function changes(): iterable
    {
        $both = static fn (string $change, string ...$seasons): array => [$change, $seasons, $seasons];

        yield 'a new season' => $both("INSERT INTO tv_seasons (id, public_id, series_id, season_number) VALUES ({new}, 'seasonThatIsNew000001', {krøniken}, 2)", 'new');
        yield 'new episodes of two seasons' => $both("INSERT INTO tv_episodes (id, public_id, series_id, season_id, episode_number, name) VALUES ({new}, 'episodeThatIsNew00001', {krøniken}, {k1}, 9, ''), (uuidv7(), 'episodeThatIsNew00002', {huset}, {h1}, 9, '')", 'h1', 'k1');
        yield 'a new file' => $both("INSERT INTO video_placements (id, public_id, library_id, video_id, series_id, relative_path, created_at) VALUES ({new}, 'fileThatIsNew00000001', {home}, {h1e1 video}, {matador}, 'new.mkv', now())", 'm1', 'm2');
        yield 'a new link' => $both('INSERT INTO video_placement_episode (id, placement_id, episode_id, sort_order) VALUES ({new}, {m1e1 file}, {m2e2}, 1)', 'm1', 'm2');
        yield 'an entry in the file index' => $both("WITH gone AS (DELETE FROM library_file_index WHERE id = {k1e1 index}) INSERT INTO library_file_index (id, library_id, path, hash, size, extension, modified_at, discovered_at) VALUES ({new}, {home}, '/media/home/m1e2.mkv ', 'hash m1e2', 1, 'mkv', 0, now())", 'k1');

        yield 'an episode that moves to another season' => $both('UPDATE tv_episodes SET season_id = {m2}, episode_number = 9 WHERE id = {m1e1}', 'm1', 'm2');
        yield 'episodes that move to another series' => $both('UPDATE tv_episodes SET series_id = {huset}, season_id = {h1}, episode_number = episode_number + 10 WHERE season_id = {k1}', 'h1', 'k1');
        yield 'an episode that is retired' => $both('UPDATE tv_episodes SET retired = TRUE WHERE id = {k1e1}', 'k1');
        yield 'another number of an episode' => ['UPDATE tv_episodes SET episode_number = 9 WHERE id = {k1e1}', [], ['k1']];
        yield 'another name of an episode' => $both("UPDATE tv_episodes SET name = 'Det forår' WHERE id = {k1e1}");
        yield 'a season that moves to another series' => $both('UPDATE tv_seasons SET series_id = {krøniken}, season_number = 2 WHERE id = {m2}', 'm2');
        yield 'another number of a season' => ['UPDATE tv_seasons SET season_number = 9 WHERE id = {k1}', [], ['k1']];
        yield 'a file that moves to another series' => $both('UPDATE video_placements SET series_id = {krøniken} WHERE id = {m1e1 file}', 'k1', 'm1', 'm2');
        yield 'a file that moves to another library' => $both('UPDATE video_placements SET library_id = {attic}, series_id = {huset} WHERE id = {k1e1 file}', 'h1', 'k1');
        yield 'what the scanner read from the name of a file' => $both("UPDATE video_placements SET raw_parse = '{}' WHERE id = {k1e1 file}");
        yield 'a link that moves to an episode of another season' => $both('UPDATE video_placement_episode SET episode_id = {k1e2} WHERE id = {m1e1 link}', 'k1', 'm1');
        yield 'a link that moves to another file' => $both('UPDATE video_placement_episode SET placement_id = {k1e2 file} WHERE id = {m2e2 link}', 'k1', 'm2');
        yield 'the order of a link' => $both('UPDATE video_placement_episode SET sort_order = 5 WHERE id = {double}', 'm1', 'm2');

        yield 'a deleted episode' => $both('DELETE FROM tv_episodes WHERE id = {k1e1}', 'k1');
        yield 'the deleted episode of a file that has two' => $both('DELETE FROM tv_episodes WHERE id = {m2e1}', 'm1', 'm2');
        yield 'deleted episodes of two series' => $both('DELETE FROM tv_episodes WHERE id IN ({k1e1}, {k1e2}, {h1e1})', 'h1', 'k1');
        yield 'a deleted file' => $both('DELETE FROM video_placements WHERE id = {m1e1 file}', 'm1', 'm2');
        yield 'a deleted link' => $both('DELETE FROM video_placement_episode WHERE id = {double}', 'm1', 'm2');
        yield 'a deleted season' => $both('DELETE FROM tv_seasons WHERE id = {k1}');
        yield 'a deleted series' => $both('DELETE FROM tv_series WHERE id = {matador}');
        yield 'a deleted library' => $both('DELETE FROM libraries WHERE id = {home}');

        yield 'another content of a file' => $both("UPDATE videos SET hash = 'other' WHERE id = {m1e2 video}", 'm1', 'm2');
        yield 'what the server read from a file' => $both("UPDATE videos SET probe = '{\"duration\": 1}' WHERE id = {k1e1 video}", 'k1');
        yield 'the length of a file' => $both('UPDATE videos SET duration = 9 WHERE id = {k1e1 video}');
        yield 'a file that is not there any more' => $both('UPDATE library_file_index SET available = FALSE WHERE id = {m1e2 index}', 'm1', 'm2');
        yield 'files of three libraries that are not there any more' => ["UPDATE library_file_index SET available = FALSE WHERE path LIKE '%e1.mkv'", ['h1', 'k1', 'm1', 'm2'], ['h1', 'k1', 'm1', 'm2', 't1']];
        yield 'another content at a path' => $both("UPDATE library_file_index SET hash = 'hash h1e1' WHERE id = {k1e1 index}", 'k1');
        yield 'a file that the index finds at another path' => $both("UPDATE library_file_index SET path = '/media/home/other.mkv' WHERE id = {k1e1 index}", 'k1');
        yield 'the file of another library' => $both('UPDATE library_file_index SET library_id = {attic} WHERE id = {k1e1 index}', 'k1');
        yield 'deleted entries of the file index' => $both('DELETE FROM library_file_index WHERE id IN ({k1e1 index}, {h1e1 index})', 'h1', 'k1');
        yield 'the size of a file' => $both('UPDATE library_file_index SET size = 9 WHERE id = {m1e2 index}');
        yield 'another folder of a library' => $both("UPDATE libraries SET path = '/media/new' WHERE id = {home}", 'k1', 'm1', 'm2');
        yield 'the analysis of intros switched on' => ['UPDATE libraries SET intro_analysis_enabled = TRUE WHERE id = {off}', ['t1'], []];
        yield 'a library without the analysis of intros' => ['UPDATE tv_episodes SET retired = TRUE WHERE id = {t1e1}', [], ['t1']];
    }

    /**
     * @param list<string> $intros
     * @param list<string> $outros
     */
    #[DataProvider('changes')]
    public function testAChangeMarksTheSameSeasonsAsBefore(string $change, array $intros, array $outros): void
    {
        $change = preg_replace_callback('/\{([^{}":]+)\}/', fn (array $name): string => $this->connection->quote($this->ids[$name[1]] ??= Uuid::v7()->toString()), $change);
        self::assertIsString($change);
        $expected = ['intro' => $intros, 'outro' => $outros];

        $marked = ['after' => $this->marked($change)];
        foreach ([Version20270102070000::class, Version20270101170000::class] as $version) {
            require_once dirname(__DIR__, 2) . '/migrations/' . substr($version, strlen('DoctrineMigrations\\')) . '.php';
            $migration = new $version($this->connection, new NullLogger());
            $migration->down(new Schema());
            foreach ($migration->getSql() as $query) {
                $this->connection->executeStatement($query->getStatement());
            }
            $marked["before {$version}"] = $this->marked($change);
        }

        self::assertSame(array_map(static fn (): array => [$expected, $expected], $marked), $marked);
    }

    /** @return list<array<string, list<string>>> the seasons by analysis, once without runs before the change and once with one for each season */
    private function marked(string $change): array
    {
        $marked = [];
        foreach ([false, true] as $hasRuns) {
            $this->connection->beginTransaction();
            foreach (['intro', 'outro'] as $analysis) {
                $this->connection->executeStatement("DELETE FROM catalog_{$analysis}_runs");
                if ($hasRuns) {
                    $this->connection->executeStatement("INSERT INTO catalog_{$analysis}_runs (library_id, season_id, requested_generation) SELECT series.library_id, season.id, 0 FROM tv_seasons season JOIN tv_series series ON series.id = season.series_id");
                }
            }
            $this->connection->executeStatement($change);
            $seasons = [];
            foreach (['intro', 'outro'] as $analysis) {
                $ids = $this->connection->fetchFirstColumn("SELECT DISTINCT season_id FROM catalog_{$analysis}_runs WHERE requested_generation > 0");
                $seasons[$analysis] = array_keys(array_intersect($this->ids, $ids));
                sort($seasons[$analysis]);
            }
            $marked[] = $seasons;
            $this->connection->rollBack();
        }

        return $marked;
    }

    /** @param array<string, mixed> $values */
    private function insert(string $name, string $table, array $values): void
    {
        $columns = $this->connection->fetchFirstColumn('SELECT attname FROM pg_attribute WHERE attrelid = CAST(? AS regclass) AND attnum > 0 AND attnotnull AND NOT atthasdef', [$table]);
        $this->ids[$name] = Uuid::v7()->toString();
        $filling = ['id' => $this->ids[$name], 'public_id' => new PublicId()->toString(), 'created_at' => 'now', 'updated_at' => 'now', 'discovered_at' => 'now'];
        $this->connection->insert($table, $values + array_intersect_key($filling, array_flip($columns)));
    }
}
