<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Finds the seasons that a change marks for the analysis of intros or outros from the keys of the changed rows, once
 * for a whole statement. The functions compared every season with a chain of conditions on the name of the changed
 * table, once for each row: PostgreSQL planned that statement anew each time, and read all seasons for a link.
 *
 * A trigger for columns can have no transition table, so libraries and videos keep their triggers for rows. The file
 * index does too, because its deletion with a library would fill a transition table that the trigger's condition skips.
 */
final class Version20270101170000 extends AbstractMigration
{
    /** What lets a library take part, and the columns of an episode and of a season whose change marks. */
    private const array ANALYSES = [
        'intro' => ['library.intro_analysis_enabled', ['series_id', 'season_id', 'retired'], ['series_id']],
        'outro' => ["library.type = 'tv_show'", ['series_id', 'season_id', 'episode_number', 'retired'], ['series_id', 'season_number']],
    ];

    private const array TRANSITION_TABLES = [
        'insert' => 'NEW TABLE AS new_rows',
        'update' => 'OLD TABLE AS old_rows NEW TABLE AS new_rows',
        'delete' => 'OLD TABLE AS old_rows',
    ];

    /** The keys of a changed row, each under the name that SEASONS gives it. */
    private const array KEYS = [
        'tv_seasons' => ['series' => 'series_id', 'seasons' => 'id'],
        'tv_episodes' => ['series' => 'series_id', 'seasons' => 'season_id'],
        'video_placements' => ['libraries' => 'library_id', 'series' => 'series_id'],
        'video_placement_episode' => ['placements' => 'placement_id', 'episodes' => 'episode_id'],
    ];

    /** The seasons that a changed row marks, in the library of its series or its file. */
    private const array SEASONS = [
        'tv_seasons' => self::OF_THE_SERIES,
        'tv_episodes' => self::OF_THE_SERIES,
        'video_placements' => <<<'SQL'
            JOIN tv_series series ON series.id = ANY(changed.series) AND series.library_id = ANY(changed.libraries)
            JOIN tv_seasons season ON season.series_id = series.id
            SQL,
        'video_placement_episode' => <<<'SQL'
            CROSS JOIN LATERAL (
                SELECT episode.season_id FROM tv_episodes episode WHERE episode.id = ANY(changed.episodes)
                UNION SELECT episode.season_id FROM video_placement_episode link JOIN tv_episodes episode ON episode.id = link.episode_id
                    WHERE link.placement_id = ANY(changed.placements)
            ) touched
            JOIN tv_seasons season ON season.id = touched.season_id
            JOIN tv_series series ON series.id = season.series_id
                AND series.library_id IN (SELECT placement.library_id FROM video_placements placement WHERE placement.id = ANY(changed.placements))
            SQL,
    ];

    private const string OF_THE_SERIES = <<<'SQL'
        JOIN tv_seasons season ON season.id = ANY(changed.seasons)
        JOIN tv_series series ON series.id = season.series_id
            AND series.library_id IN (SELECT named.library_id FROM tv_series named WHERE named.id = ANY(changed.series))
        SQL;

    public function getDescription(): string
    {
        return 'Mark seasons for the analysis of intros and outros once for a statement, from the keys of its rows';
    }

    public function up(Schema $schema): void
    {
        foreach (self::ANALYSES as $analysis => [$enabled, $episodeColumns, $seasonColumns]) {
            $this->addSql($this->rowFunction($analysis, $enabled));
            $this->addSql($this->statementFunction($analysis, $enabled, [
                'tv_seasons' => $seasonColumns,
                'tv_episodes' => $episodeColumns,
                'video_placements' => ['library_id', 'series_id', 'video_id', 'relative_path'],
                'video_placement_episode' => [],
            ]));
            foreach (array_keys(self::KEYS) as $table) {
                $this->addSql("DROP TRIGGER {$analysis}_analysis_dirty ON {$table}");
                foreach (self::TRANSITION_TABLES as $event => $transition) {
                    $this->addSql(
                        "CREATE TRIGGER {$analysis}_analysis_{$event} AFTER " . strtoupper($event) . " ON {$table} REFERENCING {$transition}"
                        . " FOR EACH STATEMENT EXECUTE FUNCTION catalog_dirty_{$analysis}_seasons_of_rows()",
                    );
                }
            }
        }
    }

    public function down(Schema $schema): void
    {
        foreach (self::ANALYSES as $analysis => [$enabled, $episodeColumns, $seasonColumns]) {
            foreach (array_keys(self::KEYS) as $table) {
                foreach (array_keys(self::TRANSITION_TABLES) as $event) {
                    $this->addSql("DROP TRIGGER {$analysis}_analysis_{$event} ON {$table}");
                }
                $this->addSql("CREATE TRIGGER {$analysis}_analysis_dirty AFTER INSERT OR DELETE OR UPDATE ON {$table} FOR EACH ROW EXECUTE FUNCTION catalog_dirty_{$analysis}_seasons()");
            }
            $this->addSql("DROP FUNCTION catalog_dirty_{$analysis}_seasons_of_rows()");
            $this->addSql($this->formerFunction($analysis, $enabled, $episodeColumns, $seasonColumns));
        }
    }

    private function rowFunction(string $analysis, string $enabled): string
    {
        $library = $this->mark($analysis, $enabled, <<<'SQL'
            tv_series series JOIN tv_seasons season ON season.series_id = series.id AND series.library_id = NEW.id
            SQL);
        $file = 'JOIN video_placement_episode link ON link.placement_id = placement.id JOIN tv_episodes episode ON episode.id = link.episode_id'
            . ' JOIN tv_seasons season ON season.id = episode.season_id JOIN tv_series series ON series.id = season.series_id';
        $video = $this->mark($analysis, $enabled, "video_placements placement {$file} AND placement.video_id = NEW.id");
        $indexed = $this->mark($analysis, $enabled, <<<SQL
            videos video
            JOIN video_placements placement ON placement.video_id = video.id AND video.hash IN (OLD.hash, NEW.hash)
            JOIN libraries holder ON holder.id = placement.library_id AND holder.id IN (OLD.library_id, NEW.library_id)
                AND rtrim(holder.path, '/') || '/' || placement.relative_path IN (OLD.path, NEW.path)
            {$file} AND series.library_id = placement.library_id
            SQL);

        return <<<SQL
            CREATE OR REPLACE FUNCTION catalog_dirty_{$analysis}_seasons() RETURNS trigger LANGUAGE plpgsql AS \$\$
            BEGIN
                IF TG_TABLE_NAME = 'libraries' THEN
                    {$this->libraryGuard($analysis)}
                    {$library}
                ELSIF TG_TABLE_NAME = 'videos' THEN
                    IF (OLD.hash, OLD.probe) IS DISTINCT FROM (NEW.hash, NEW.probe) THEN
                        {$video}
                    END IF;
                ELSIF TG_OP <> 'UPDATE' OR (OLD.hash, OLD.path, OLD.available, OLD.library_id) IS DISTINCT FROM (NEW.hash, NEW.path, NEW.available, NEW.library_id) THEN
                    {$indexed}
                END IF;
                RETURN NULL;
            END \$\$
            SQL;
    }

    private function libraryGuard(string $analysis): string
    {
        return $analysis === 'outro' ? 'IF OLD.path IS NOT DISTINCT FROM NEW.path THEN RETURN NULL; END IF;' : <<<'SQL'
            IF (OLD.intro_analysis_enabled, OLD.path) IS NOT DISTINCT FROM (NEW.intro_analysis_enabled, NEW.path) THEN RETURN NULL; END IF;
            -- A disable invalidates the active generation even if it is immediately enabled again.
            IF NOT NEW.intro_analysis_enabled THEN
                UPDATE catalog_intro_runs SET requested_generation = requested_generation + 1, progress = '{}', scratch_bytes = 0, due_at = clock_timestamp() WHERE library_id = NEW.id;
                DELETE FROM catalog_intro_windows WHERE library_id = NEW.id;
                RETURN NULL;
            END IF;
            SQL;
    }

    /** @param array<string, list<string>> $compared the columns whose change marks, by table; none for every update */
    private function statementFunction(string $analysis, string $enabled, array $compared): string
    {
        $branches = '';
        foreach ($compared as $table => $columns) {
            $row = static fn (string $name): string => '(' . implode(', ', array_map(static fn (string $column): string => "{$name}.{$column}", $columns)) . ')';
            $changed = $columns === [] ? '' : ' WHERE ' . $row('o') . ' IS DISTINCT FROM ' . $row('n');
            $mark = fn (string $rows, string ...$names): string => $this->mark($analysis, $enabled, '(SELECT ' . self::keys($table, ...$names) . " FROM {$rows}) changed " . self::SEASONS[$table]);
            $branches .= <<<SQL
                WHEN '{$table}' THEN
                    IF TG_OP = 'INSERT' THEN
                        {$mark('new_rows n', 'n')}
                    ELSIF TG_OP = 'DELETE' THEN
                        {$mark('old_rows o', 'o')}
                    ELSE
                        {$mark("old_rows o JOIN new_rows n USING (id){$changed}", 'o', 'n')}
                    END IF;

                SQL;
        }

        return <<<SQL
            CREATE FUNCTION catalog_dirty_{$analysis}_seasons_of_rows() RETURNS trigger LANGUAGE plpgsql AS \$\$
            BEGIN
                CASE TG_TABLE_NAME
                {$branches}
                END CASE;
                RETURN NULL;
            END \$\$
            SQL;
    }

    /** The keys of the named row or, for an update, of the old and the new row together. */
    private static function keys(string $table, string ...$rows): string
    {
        $keys = [];
        foreach (self::KEYS[$table] as $name => $column) {
            $keys[] = 'ARRAY[' . implode(', ', array_map(static fn (string $row): string => "{$row}.{$column}", $rows)) . "] AS {$name}";
        }

        return implode(', ', $keys);
    }

    /** @param string $source a FROM clause with the tables `season` and `series` */
    private function mark(string $analysis, string $enabled, string $source): string
    {
        return <<<SQL
            INSERT INTO catalog_{$analysis}_runs (library_id, season_id)
            SELECT DISTINCT series.library_id, season.id FROM {$source}
            JOIN libraries library ON library.id = series.library_id AND {$enabled}
            ORDER BY 1, 2
            ON CONFLICT (library_id, season_id) DO UPDATE SET requested_generation = catalog_{$analysis}_runs.requested_generation + 1, due_at = clock_timestamp();
            SQL;
    }

    /**
     * @param list<string> $episodeColumns
     * @param list<string> $seasonColumns
     */
    private function formerFunction(string $analysis, string $enabled, array $episodeColumns, array $seasonColumns): string
    {
        $row = static fn (string $name, array $columns): string => '(' . implode(', ', array_map(static fn (string $column): string => $name . ($column === 'probe' ? '->' : '->>') . "'{$column}'", $columns)) . ')';
        $unchanged = static fn (string $table, array $columns): string => "IF TG_OP = 'UPDATE' AND TG_TABLE_NAME = '{$table}' AND {$row('previous', $columns)} IS NOT DISTINCT FROM {$row('current_row', $columns)} THEN RETURN NULL; END IF;";

        return <<<SQL
            CREATE OR REPLACE FUNCTION catalog_dirty_{$analysis}_seasons() RETURNS trigger LANGUAGE plpgsql AS \$\$
            DECLARE previous JSONB; current_row JSONB; old_library UUID; new_library UUID;
            BEGIN
             IF TG_OP <> 'INSERT' THEN previous := to_jsonb(OLD); END IF;
             IF TG_OP <> 'DELETE' THEN current_row := to_jsonb(NEW); END IF;
             {$unchanged('library_file_index', ['hash', 'path', 'available', 'library_id'])}
             {$unchanged('video_placements', ['library_id', 'series_id', 'video_id', 'relative_path'])}
             {$unchanged('tv_episodes', $episodeColumns)}
             {$unchanged('tv_seasons', $seasonColumns)}
             {$unchanged('videos', ['hash', 'probe'])}
             IF TG_TABLE_NAME = 'libraries' THEN
               {$this->libraryGuard($analysis)}
               old_library := NEW.id; new_library := NEW.id;
             ELSIF TG_TABLE_NAME IN ('video_placements', 'library_file_index') THEN
               old_library := (previous->>'library_id')::uuid; new_library := (current_row->>'library_id')::uuid;
             ELSIF TG_TABLE_NAME = 'video_placement_episode' THEN
               SELECT library_id INTO old_library FROM video_placements WHERE id = (previous->>'placement_id')::uuid;
               SELECT library_id INTO new_library FROM video_placements WHERE id = (current_row->>'placement_id')::uuid;
             ELSIF TG_TABLE_NAME IN ('tv_episodes','tv_seasons') THEN
               SELECT library_id INTO old_library FROM tv_series WHERE id = (previous->>'series_id')::uuid;
               SELECT library_id INTO new_library FROM tv_series WHERE id = (current_row->>'series_id')::uuid;
             END IF;
             INSERT INTO catalog_{$analysis}_runs (library_id, season_id)
             SELECT series.library_id, season.id FROM tv_seasons season JOIN tv_series series ON series.id = season.series_id
             JOIN libraries library ON library.id = series.library_id
             WHERE {$enabled} AND (TG_TABLE_NAME = 'videos' OR series.library_id IN (old_library, new_library)) AND (
             TG_TABLE_NAME = 'libraries'
             OR (TG_TABLE_NAME = 'videos' AND EXISTS (SELECT 1 FROM video_placements p JOIN video_placement_episode link ON link.placement_id = p.id JOIN tv_episodes episode ON episode.id = link.episode_id WHERE episode.season_id = season.id AND p.video_id IN ((previous->>'id')::uuid, (current_row->>'id')::uuid)))
             OR (TG_TABLE_NAME = 'video_placements' AND series.id IN ((previous->>'series_id')::uuid, (current_row->>'series_id')::uuid))
             OR (TG_TABLE_NAME = 'tv_seasons' AND season.id IN ((previous->>'id')::uuid, (current_row->>'id')::uuid))
             OR (TG_TABLE_NAME = 'tv_episodes' AND season.id IN ((previous->>'season_id')::uuid, (current_row->>'season_id')::uuid))
             OR (TG_TABLE_NAME = 'video_placement_episode' AND season.id IN
                 (SELECT season_id FROM tv_episodes WHERE id IN ((previous->>'episode_id')::uuid, (current_row->>'episode_id')::uuid)
                  UNION SELECT episode.season_id FROM video_placement_episode link JOIN tv_episodes episode ON episode.id = link.episode_id
                  WHERE link.placement_id IN ((previous->>'placement_id')::uuid, (current_row->>'placement_id')::uuid)))
             OR (TG_TABLE_NAME = 'library_file_index' AND EXISTS (
                SELECT 1 FROM video_placements p JOIN videos v ON v.id = p.video_id
                JOIN video_placement_episode link ON link.placement_id = p.id JOIN tv_episodes episode ON episode.id = link.episode_id
                WHERE episode.season_id = season.id AND p.library_id = series.library_id
                AND v.hash IN (previous->>'hash', current_row->>'hash')
                AND rtrim(library.path, '/') || '/' || p.relative_path IN (previous->>'path', current_row->>'path')
             ))
            )
             ON CONFLICT (library_id, season_id) DO UPDATE SET requested_generation = catalog_{$analysis}_runs.requested_generation + 1, due_at = clock_timestamp();
             RETURN NULL;
            END \$\$
            SQL;
    }
}
