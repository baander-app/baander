<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The inbox of the live updates holds each scope once for a transaction. Doctrine changes one row per statement, so an
 * import recorded the readers of an artist again with each of its songs and credits.
 *
 * Files that appear, vanish or change resolve their readers and the seasons whose analysis they concern once for a
 * statement. The functions that mark seasons no longer join the old rows with the new ones: PL/pgSQL keeps the plan of
 * the first call, and a nested loop that suits one row compares each of 10,000 rows with all others.
 */
final class Version20270102070000 extends AbstractMigration
{
    /** The columns of a file whose change a reader can see. */
    private const string FILE = 'id,library_id,path,hash,size,extension,modified_at,available';

    private const string FILE_INDEX = "'{" . self::FILE . "}', '{catalog,libraries,activity,admin-media,playlists,recommendations}', '{library}'";

    /** The condition that lets a library take part, by analysis. */
    private const array ANALYSES = ['intro' => 'library.intro_analysis_enabled', 'outro' => "library.type = 'tv_show'"];

    /** The columns that lead from a changed row to its seasons. */
    private const array KEYS = [
        'tv_seasons' => ['series_id', 'id'],
        'tv_episodes' => ['series_id', 'season_id'],
        'video_placements' => ['library_id', 'series_id'],
        'video_placement_episode' => ['placement_id', 'episode_id'],
        'library_file_index' => ['library_id', 'hash', 'path'],
    ];

    /** The seasons that the keys in `changed` mark, in the library of their series or file. */
    private const array SEASONS = [
        'tv_seasons' => <<<'SQL'
            JOIN tv_series named ON named.id = changed.series_id
            JOIN tv_seasons season ON season.id = changed.id
            JOIN tv_series series ON series.id = season.series_id AND series.library_id = named.library_id
            SQL,
        'tv_episodes' => <<<'SQL'
            JOIN tv_series named ON named.id = changed.series_id
            JOIN tv_seasons season ON season.id = changed.season_id
            JOIN tv_series series ON series.id = season.series_id AND series.library_id = named.library_id
            SQL,
        'video_placements' => <<<'SQL'
            JOIN tv_series series ON series.id = changed.series_id AND series.library_id = changed.library_id
            JOIN tv_seasons season ON season.series_id = series.id
            SQL,
        'video_placement_episode' => <<<'SQL'
            JOIN video_placements placement ON placement.id = changed.placement_id
            CROSS JOIN LATERAL (
                SELECT changed.episode_id UNION SELECT link.episode_id FROM video_placement_episode link WHERE link.placement_id = changed.placement_id
            ) touched
            JOIN tv_episodes episode ON episode.id = touched.episode_id
            JOIN tv_seasons season ON season.id = episode.season_id
            JOIN tv_series series ON series.id = season.series_id AND series.library_id = placement.library_id
            SQL,
        'library_file_index' => <<<'SQL'
            JOIN libraries holder ON holder.id = changed.library_id
            JOIN videos video ON video.hash = changed.hash
            JOIN video_placements placement ON placement.video_id = video.id AND placement.library_id = changed.library_id
                AND rtrim(holder.path, '/') || '/' || placement.relative_path = changed.path
            SQL . "\n" . self::OF_THE_PLACEMENT . ' AND series.library_id = changed.library_id',
    ];

    /** The keys of a row and its seasons before this migration, when an update gave each key as an array of its old and its new value. */
    private const array FORMER_KEYS = [
        'tv_seasons' => ['series' => 'series_id', 'seasons' => 'id'],
        'tv_episodes' => ['series' => 'series_id', 'seasons' => 'season_id'],
        'video_placements' => ['libraries' => 'library_id', 'series' => 'series_id'],
        'video_placement_episode' => ['placements' => 'placement_id', 'episodes' => 'episode_id'],
    ];

    private const array FORMER_SEASONS = [
        'tv_seasons' => self::FORMERLY_OF_THE_SERIES,
        'tv_episodes' => self::FORMERLY_OF_THE_SERIES,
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

    private const string FORMERLY_OF_THE_SERIES = <<<'SQL'
        JOIN tv_seasons season ON season.id = ANY(changed.seasons)
        JOIN tv_series series ON series.id = season.series_id
            AND series.library_id IN (SELECT named.library_id FROM tv_series named WHERE named.id = ANY(changed.series))
        SQL;

    private const string OF_THE_PLACEMENT = 'JOIN video_placement_episode link ON link.placement_id = placement.id JOIN tv_episodes episode ON episode.id = link.episode_id'
        . ' JOIN tv_seasons season ON season.id = episode.season_id JOIN tv_series series ON series.id = season.series_id';

    public function getDescription(): string
    {
        return 'Record a scope of the live updates once for a transaction, and changed files once for a statement';
    }

    public function up(Schema $schema): void
    {
        foreach (self::ANALYSES as $analysis => $enabled) {
            $this->addSql($this->seasonsOfRows($analysis, $enabled));
        }
        $this->addSql($this->captureOfFiles());
        $this->replaceCaptures(' ON CONFLICT (transaction_id,family,scope_kind,scope_id) DO NOTHING');

        // From here on, members wait until the migration commits. An import locks files before it writes into the inbox; the
        // deletion of a title locks them in the other order, so nothing may write while this runs.
        foreach (['query_capture_insert', 'query_capture_before', 'query_capture_delete', 'intro_analysis_dirty', 'outro_analysis_dirty'] as $trigger) {
            $this->addSql("DROP TRIGGER {$trigger} ON library_file_index");
        }
        foreach (['insert', 'update', 'delete'] as $event) {
            $this->onFiles('query_capture', $event, 'query_', 'query_live_capture_files_statement(' . self::FILE_INDEX . ')');
            foreach (array_keys(self::ANALYSES) as $analysis) {
                $this->onFiles("{$analysis}_analysis", $event, '', "catalog_dirty_{$analysis}_seasons_of_rows()");
            }
        }
        foreach (self::ANALYSES as $analysis => $enabled) {
            $this->addSql($this->seasonsOfRow($analysis, $enabled));
        }
        $this->addSql('DROP FUNCTION query_live_capture_deleted_files()');

        $this->addSql('ALTER TABLE query_change_inbox ADD COLUMN transaction_id xid8 DEFAULT pg_current_xact_id() NOT NULL');
        // The rows that are there all get the ID of this transaction.
        $this->addSql(<<<'SQL'
            DELETE FROM query_change_inbox later
            USING (SELECT family, scope_kind, scope_id, min(id) AS id FROM query_change_inbox GROUP BY family, scope_kind, scope_id) first
            WHERE (first.family, first.scope_kind, first.scope_id) = (later.family, later.scope_kind, later.scope_id) AND first.id < later.id
            SQL);
        $this->addSql('CREATE UNIQUE INDEX uniq_query_change_inbox_transaction_id_family_scope ON query_change_inbox (transaction_id, family, scope_kind, scope_id)');
        // The oldest row is the one with the lowest ID.
        $this->addSql('DROP INDEX idx_query_change_inbox_created_at');
    }

    public function down(Schema $schema): void
    {
        $this->addSql($this->captureOfDeletedFiles());
        $this->replaceCaptures('');
        foreach (self::ANALYSES as $analysis => $enabled) {
            $this->addSql($this->formerSeasonsOfRow($analysis, $enabled));
        }

        foreach (['insert', 'update', 'delete'] as $event) {
            foreach (['query_capture', 'intro_analysis', 'outro_analysis'] as $trigger) {
                $this->addSql("DROP TRIGGER {$trigger}_{$event} ON library_file_index");
            }
        }
        foreach (array_keys(self::ANALYSES) as $analysis) {
            $this->addSql("CREATE TRIGGER {$analysis}_analysis_dirty AFTER INSERT OR DELETE OR UPDATE ON library_file_index FOR EACH ROW WHEN (pg_trigger_depth() = 0) EXECUTE FUNCTION catalog_dirty_{$analysis}_seasons()");
        }
        $this->addSql('CREATE TRIGGER query_capture_insert AFTER INSERT ON library_file_index FOR EACH ROW EXECUTE FUNCTION query_live_capture_row(' . self::FILE_INDEX . ')');
        $this->addSql('CREATE TRIGGER query_capture_before BEFORE UPDATE ON library_file_index FOR EACH ROW WHEN (pg_trigger_depth() = 0) EXECUTE FUNCTION query_live_capture_row(' . self::FILE_INDEX . ')');
        $this->onFiles('query_capture', 'delete', 'query_', 'query_live_capture_deleted_files(' . self::FILE_INDEX . ')');
        $this->addSql('DROP FUNCTION query_live_capture_files_statement()');
        foreach (self::ANALYSES as $analysis => $enabled) {
            $this->addSql($this->formerSeasonsOfRows($analysis, $enabled));
        }

        // The index goes with its column.
        $this->addSql('ALTER TABLE query_change_inbox DROP COLUMN transaction_id');
        $this->addSql('CREATE INDEX idx_query_change_inbox_created_at ON query_change_inbox (created_at)');
    }

    /**
     * The cascade of a library's deletion fires the trigger too, and the library's own triggers stand for its rows.
     *
     * @param 'insert'|'update'|'delete' $event
     * @param string                     $prefix starts the names of the transition tables that the function reads
     */
    private function onFiles(string $trigger, string $event, string $prefix, string $function): void
    {
        $transition = match ($event) {
            'insert' => "NEW TABLE AS {$prefix}new_rows",
            'update' => "OLD TABLE AS {$prefix}old_rows NEW TABLE AS {$prefix}new_rows",
            'delete' => "OLD TABLE AS {$prefix}old_rows",
        };
        $this->addSql("CREATE TRIGGER {$trigger}_{$event} AFTER " . strtoupper($event) . " ON library_file_index REFERENCING {$transition} FOR EACH STATEMENT WHEN (pg_trigger_depth() = 0) EXECUTE FUNCTION {$function}");
    }

    /**
     * Reads the keys of the changed rows into arrays, and ends the function when there are none. An UPDATE compares old
     * and new rows as one set: a join of both would keep the plan of the session's first call, and a nested loop that
     * suits one row compares each of 10,000 with all others.
     *
     * @param string       $prefix    starts the names of the transition tables
     * @param list<string> $keys      the columns that are read, each into the variable that arrays() names
     * @param list<string> $compared  the columns that make an updated row a changed one; none when every update does
     * @param string       $condition a join that leaves rows out, or none
     */
    private function changedKeys(string $prefix, array $keys, array $compared, string $condition = ''): string
    {
        $read = static fn (string $rows): string => 'SELECT ' . implode(',', array_map(static fn (string $key): string => "array_agg(changed.{$key})", $keys))
            . ' INTO ' . self::arrays($keys) . " FROM {$rows} changed{$condition};";
        $columns = implode(',', array_unique(['id', ...$keys, ...$compared]));
        $unequal = $compared === [] ? '' : " GROUP BY {$columns} HAVING sum(side)<>0";
        $distinct = implode(',', $keys);
        $first = self::arrays([$keys[0]]);

        return <<<SQL
            IF TG_OP='INSERT' THEN
                {$read("{$prefix}new_rows")}
            ELSIF TG_OP='DELETE' THEN
                {$read("{$prefix}old_rows")}
            ELSE
                {$read("(SELECT DISTINCT {$distinct} FROM (SELECT {$columns},1 side FROM {$prefix}old_rows UNION ALL SELECT {$columns},-1 FROM {$prefix}new_rows) image{$unequal})")}
            END IF;
            IF {$first} IS NULL THEN
                RETURN NULL;
            END IF;
            SQL;
    }

    /** @param list<string> $keys */
    private static function arrays(array $keys): string
    {
        return implode(',', array_map(static fn (string $key): string => $key . ($key === 'hash' ? 'es' : 's'), $keys));
    }

    /** Besides the readers of its library, a file reaches those who have its song. */
    private function captureOfFiles(): string
    {
        return <<<SQL
            CREATE FUNCTION query_live_capture_files_statement() RETURNS trigger
                LANGUAGE plpgsql
                SET plan_cache_mode = 'force_generic_plan'
                AS \$\$
            DECLARE
                families text[] := TG_ARGV[1]::text[];
                library_ids uuid[];
                paths text[];
                song_ids uuid[];
            BEGIN
                {$this->changedKeys('query_', ['library_id', 'path'], explode(',', self::FILE))}
                -- By the path first: the library alone pairs each file with all of its albums.
                song_ids:=ARRAY(WITH named AS MATERIALIZED (SELECT s.id,s.album_id,file.library_id FROM unnest(library_ids,paths) file(library_id,path) JOIN songs s ON s.path=file.path)
                    SELECT DISTINCT named.id FROM named JOIN albums a ON a.id=named.album_id AND a.library_id=named.library_id);
                INSERT INTO query_change_inbox(family,scope_kind,scope_id)
                SELECT f,'admin','*' FROM unnest(families) f WHERE f LIKE 'admin-%'
                UNION SELECT f,'library',l::text FROM unnest(families) f CROSS JOIN unnest(library_ids) l WHERE f IN ('catalog','libraries','lyrics')
                UNION SELECT d.family,d.scope_kind,d.scope_id FROM query_live_dependents(families,false,song_ids,ARRAY[]::uuid[],ARRAY[]::uuid[],ARRAY[]::uuid[]) d
                ON CONFLICT (transaction_id,family,scope_kind,scope_id) DO NOTHING;
                RETURN NULL;
            END;
            \$\$
            SQL;
    }

    private function captureOfDeletedFiles(): string
    {
        return <<<'SQL'
            CREATE FUNCTION query_live_capture_deleted_files() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                INSERT INTO query_change_inbox(family,scope_kind,scope_id)
                SELECT DISTINCT resolved.family,resolved.scope_kind,resolved.scope_id
                FROM (
                    SELECT DISTINCT jsonb_build_object('library_id',file.library_id,'path',song.path) audience
                    FROM query_old_rows file
                    LEFT JOIN (songs song JOIN albums album ON album.id=song.album_id) ON song.path=file.path AND album.library_id=file.library_id
                ) audiences
                CROSS JOIN LATERAL query_live_capture(TG_TABLE_NAME,audience,TG_ARGV[1]::text[],TG_ARGV[2]::text[]) resolved;
                RETURN NULL;
            END;
            $$
            SQL;
    }

    /** @param string $conflict the clause that skips the scopes which the transaction has recorded, or none */
    private function replaceCaptures(string $conflict): void
    {
        $this->addSql(<<<SQL
            CREATE OR REPLACE FUNCTION query_live_capture_row() RETURNS trigger
                LANGUAGE plpgsql
                AS \$\$
            DECLARE
                old_data jsonb;
                new_data jsonb;
                relevant text[] := TG_ARGV[0]::text[];
            BEGIN
                IF TG_OP<>'INSERT' THEN old_data:=to_jsonb(OLD); END IF;
                IF TG_OP<>'DELETE' THEN new_data:=to_jsonb(NEW); END IF;
                IF TG_OP='UPDATE' AND NOT EXISTS (SELECT 1 FROM unnest(relevant) c WHERE old_data->c IS DISTINCT FROM new_data->c) THEN
                    IF TG_TABLE_NAME='users' AND ((old_data->>'totp_secret_ciphertext' IS NULL) IS DISTINCT FROM (new_data->>'totp_secret_ciphertext' IS NULL)) THEN
                        INSERT INTO query_change_inbox(family,scope_kind,scope_id)
                        SELECT DISTINCT 'account','user',principal
                        FROM (VALUES (old_data->>'id'),(new_data->>'id')) recipients(principal)
                        WHERE principal IS NOT NULL{$conflict};
                    END IF;
                    RETURN NEW;
                END IF;
                INSERT INTO query_change_inbox(family,scope_kind,scope_id)
                SELECT DISTINCT resolved.family,resolved.scope_kind,resolved.scope_id
                FROM (SELECT old_data row_data WHERE old_data IS NOT NULL UNION SELECT new_data WHERE new_data IS NOT NULL) images
                CROSS JOIN LATERAL query_live_capture(TG_TABLE_NAME,images.row_data,TG_ARGV[1]::text[],TG_ARGV[2]::text[]) resolved{$conflict};
                IF TG_OP='DELETE' THEN RETURN OLD; END IF;
                RETURN NEW;
            END;
            \$\$
            SQL);

        $this->addSql(<<<SQL
            CREATE OR REPLACE FUNCTION query_live_capture_statement() RETURNS trigger
                LANGUAGE plpgsql
                AS \$_\$
            DECLARE
                named text[] := TG_ARGV[3]::text[];
                changed text := CASE TG_OP WHEN 'INSERT' THEN 'query_new_rows' WHEN 'DELETE' THEN 'query_old_rows' ELSE query_live_changed_rows(TG_ARGV[0]::text[],named) END;
                audience text := (SELECT string_agg(format('%1\$L,%1\$I',c),',') FROM unnest(named) c);
            BEGIN
                EXECUTE format('INSERT INTO query_change_inbox(family,scope_kind,scope_id)
                    SELECT DISTINCT resolved.family,resolved.scope_kind,resolved.scope_id
                    FROM (SELECT DISTINCT jsonb_build_object(%s) audience FROM %s) audiences
                    CROSS JOIN LATERAL query_live_capture(\$1,audience,\$2,\$3) resolved{$conflict}',audience,changed)
                USING TG_TABLE_NAME,TG_ARGV[1]::text[],TG_ARGV[2]::text[];
                RETURN NULL;
            END;
            \$_\$
            SQL);

        $this->addSql(<<<SQL
            CREATE OR REPLACE FUNCTION query_live_capture_songs_statement() RETURNS trigger
                LANGUAGE plpgsql
                SET plan_cache_mode = 'force_generic_plan'
                AS \$_\$
            DECLARE
                families text[] := TG_ARGV[1]::text[];
                named text[] := CASE TG_TABLE_NAME WHEN 'songs' THEN ARRAY['id','album_id'] WHEN 'artist_song' THEN ARRAY['song_id','artist_id'] WHEN 'artist_album' THEN ARRAY['album_id','artist_id'] WHEN 'genre_song' THEN ARRAY['song_id'] END;
                changed text := CASE TG_OP WHEN 'INSERT' THEN 'query_new_rows' WHEN 'DELETE' THEN 'query_old_rows' ELSE query_live_changed_rows(TG_ARGV[0]::text[],named) END;
                song_ids uuid[];
                album_ids uuid[];
                artist_ids uuid[];
            BEGIN
                EXECUTE format('SELECT %s,%s,%s FROM %s',
                    CASE WHEN 'song_id'=ANY(named) THEN 'array_agg(DISTINCT song_id)' WHEN 'id'=ANY(named) THEN 'array_agg(DISTINCT id)' ELSE 'NULL' END,
                    CASE WHEN 'album_id'=ANY(named) THEN 'array_agg(DISTINCT album_id)' ELSE 'NULL' END,
                    CASE WHEN 'artist_id'=ANY(named) THEN 'array_agg(DISTINCT artist_id)' ELSE 'NULL' END,
                    changed) INTO song_ids,album_ids,artist_ids;
                IF song_ids IS NULL AND album_ids IS NULL THEN
                    RETURN NULL;
                END IF;
                song_ids:=coalesce(song_ids,ARRAY(SELECT s.id FROM songs s WHERE s.album_id=ANY(album_ids)));
                album_ids:=coalesce(album_ids,ARRAY(SELECT DISTINCT s.album_id FROM songs s WHERE s.id=ANY(song_ids)));
                INSERT INTO query_change_inbox(family,scope_kind,scope_id)
                SELECT f,'admin','*' FROM unnest(families) f WHERE f LIKE 'admin-%'
                UNION SELECT f,'library',a.library_id::text FROM albums a CROSS JOIN unnest(families) f WHERE a.id=ANY(album_ids) AND f IN ('catalog','libraries','lyrics')
                UNION SELECT d.family,d.scope_kind,d.scope_id FROM query_live_dependents(families,false,song_ids,album_ids,coalesce(artist_ids,ARRAY[]::uuid[]),ARRAY[]::uuid[]) d{$conflict};
                RETURN NULL;
            END;
            \$_\$
            SQL);

        $this->addSql(<<<SQL
            CREATE OR REPLACE FUNCTION query_live_capture_users_statement() RETURNS trigger
                LANGUAGE plpgsql
                AS \$_\$
            DECLARE
                families text[] := TG_ARGV[1]::text[];
                ignored text[];
                principals text[];
            BEGIN
                IF TG_OP='INSERT' THEN
                    principals:=ARRAY(SELECT DISTINCT n.user_id::text FROM query_new_rows n);
                ELSIF TG_OP='DELETE' THEN
                    principals:=ARRAY(SELECT DISTINCT o.user_id::text FROM query_old_rows o);
                ELSIF (SELECT count(*) FROM (SELECT FROM query_new_rows LIMIT 100) few)<100 THEN
                    -- Most writes of a member change one row, and planning the other comparison takes longer than all of this.
                    ignored:=ARRAY(SELECT a.attname::text FROM pg_attribute a WHERE a.attrelid=TG_RELID AND a.attname<>ALL(TG_ARGV[0]::text[]));
                    principals:=ARRAY(SELECT DISTINCT changed.value->>'user_id' FROM (
                        SELECT compared.value FROM (SELECT to_jsonb(o)-ignored value,1 side FROM query_old_rows o UNION ALL SELECT to_jsonb(n)-ignored,-1 FROM query_new_rows n) compared
                        GROUP BY compared.value HAVING sum(compared.side)<>0) changed);
                ELSE
                    EXECUTE 'SELECT ARRAY(SELECT DISTINCT user_id::text FROM '||query_live_changed_rows(TG_ARGV[0]::text[],ARRAY['user_id'])||')' INTO principals;
                END IF;
                IF cardinality(principals)>0 THEN
                    INSERT INTO query_change_inbox(family,scope_kind,scope_id)
                    SELECT f,'user',p FROM unnest(families) f CROSS JOIN unnest(principals) p WHERE f NOT LIKE 'admin-%' AND p IS NOT NULL
                    UNION ALL SELECT f,'admin','*' FROM unnest(families) f WHERE f LIKE 'admin-%'{$conflict};
                END IF;
                RETURN NULL;
            END;
            \$_\$
            SQL);
    }

    /** What libraries and videos mark: their triggers name columns, which excludes transition tables. */
    private function seasonsOfRow(string $analysis, string $enabled): string
    {
        return $this->rowFunction($analysis, <<<SQL
            ELSIF (OLD.hash, OLD.probe) IS DISTINCT FROM (NEW.hash, NEW.probe) THEN
                        {$this->ofTheVideo($analysis, $enabled)}
                    END IF;
            SQL, $enabled);
    }

    private function formerSeasonsOfRow(string $analysis, string $enabled): string
    {
        $placement = self::OF_THE_PLACEMENT;
        $indexed = $this->mark($analysis, $enabled, <<<SQL
            videos video
            JOIN video_placements placement ON placement.video_id = video.id AND video.hash IN (OLD.hash, NEW.hash)
            JOIN libraries holder ON holder.id = placement.library_id AND holder.id IN (OLD.library_id, NEW.library_id)
                AND rtrim(holder.path, '/') || '/' || placement.relative_path IN (OLD.path, NEW.path)
            {$placement} AND series.library_id = placement.library_id
            SQL);

        return $this->rowFunction($analysis, <<<SQL
            ELSIF TG_TABLE_NAME = 'videos' THEN
                        IF (OLD.hash, OLD.probe) IS DISTINCT FROM (NEW.hash, NEW.probe) THEN
                            {$this->ofTheVideo($analysis, $enabled)}
                        END IF;
                    ELSIF TG_OP <> 'UPDATE' OR (OLD.hash, OLD.path, OLD.available, OLD.library_id) IS DISTINCT FROM (NEW.hash, NEW.path, NEW.available, NEW.library_id) THEN
                        {$indexed}
                    END IF;
            SQL, $enabled);
    }

    private function ofTheVideo(string $analysis, string $enabled): string
    {
        return $this->mark($analysis, $enabled, 'video_placements placement ' . self::OF_THE_PLACEMENT . ' AND placement.video_id = NEW.id');
    }

    /** @param string $others the branches of the tables besides libraries */
    private function rowFunction(string $analysis, string $others, string $enabled): string
    {
        $guard = $analysis === 'outro' ? 'IF OLD.path IS NOT DISTINCT FROM NEW.path THEN RETURN NULL; END IF;' : <<<'SQL'
            IF (OLD.intro_analysis_enabled, OLD.path) IS NOT DISTINCT FROM (NEW.intro_analysis_enabled, NEW.path) THEN RETURN NULL; END IF;
            -- A disable invalidates the active generation even if it is immediately enabled again.
            IF NOT NEW.intro_analysis_enabled THEN
                UPDATE catalog_intro_runs SET requested_generation = requested_generation + 1, progress = '{}', scratch_bytes = 0, due_at = clock_timestamp() WHERE library_id = NEW.id;
                DELETE FROM catalog_intro_windows WHERE library_id = NEW.id;
                RETURN NULL;
            END IF;
            SQL;
        $library = $this->mark($analysis, $enabled, 'tv_series series JOIN tv_seasons season ON season.series_id = series.id AND series.library_id = NEW.id');

        return <<<SQL
            CREATE OR REPLACE FUNCTION catalog_dirty_{$analysis}_seasons() RETURNS trigger LANGUAGE plpgsql AS \$\$
            BEGIN
                IF TG_TABLE_NAME = 'libraries' THEN
                    {$guard}
                    {$library}
                {$others}
                RETURN NULL;
            END \$\$
            SQL;
    }

    /**
     * The settings keep the plan that leads from key to key: one for a statement with one row as well as with
     * thousands, the other also while the tables have no statistics, as in the first import of a library. PostgreSQL
     * would otherwise read all seasons of the library.
     */
    private function seasonsOfRows(string $analysis, string $enabled): string
    {
        $branches = '';
        foreach (self::KEYS as $table => $keys) {
            // Most files belong to a library that takes no part in the analysis, such as one with music.
            $condition = $table === 'library_file_index' ? " JOIN libraries library ON library.id = changed.library_id AND {$enabled}" : '';
            $changed = 'unnest(' . self::arrays($keys) . ') changed(' . implode(',', $keys) . ') ';
            $branches .= <<<SQL
                WHEN '{$table}' THEN
                    {$this->changedKeys('', $keys, self::compared($analysis, $table), $condition)}
                    {$this->mark($analysis, $enabled, $changed . self::SEASONS[$table])}

                SQL;
        }

        return <<<SQL
            CREATE OR REPLACE FUNCTION catalog_dirty_{$analysis}_seasons_of_rows() RETURNS trigger
                LANGUAGE plpgsql
                SET plan_cache_mode = 'force_generic_plan'
                SET join_collapse_limit = 1
                AS \$\$
            DECLARE
                ids uuid[];
                series_ids uuid[];
                season_ids uuid[];
                episode_ids uuid[];
                placement_ids uuid[];
                library_ids uuid[];
                hashes text[];
                paths text[];
            BEGIN
                CASE TG_TABLE_NAME
                {$branches}
                END CASE;
                RETURN NULL;
            END \$\$
            SQL;
    }

    private function formerSeasonsOfRows(string $analysis, string $enabled): string
    {
        $branches = '';
        foreach (self::FORMER_KEYS as $table => $keys) {
            $row = static fn (string $name): string => '(' . implode(', ', array_map(static fn (string $column): string => "{$name}.{$column}", self::compared($analysis, $table))) . ')';
            $changed = self::compared($analysis, $table) === [] ? '' : ' WHERE ' . $row('o') . ' IS DISTINCT FROM ' . $row('n');
            $mark = fn (string $rows, string ...$names): string => $this->mark($analysis, $enabled, '(SELECT ' . self::formerKeys($keys, ...$names) . " FROM {$rows}) changed " . self::FORMER_SEASONS[$table]);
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
            CREATE OR REPLACE FUNCTION catalog_dirty_{$analysis}_seasons_of_rows() RETURNS trigger LANGUAGE plpgsql AS \$\$
            BEGIN
                CASE TG_TABLE_NAME
                {$branches}
                END CASE;
                RETURN NULL;
            END \$\$
            SQL;
    }

    /** @return list<string> the columns whose change marks; none when every update does */
    private static function compared(string $analysis, string $table): array
    {
        return match ($table) {
            'tv_seasons' => $analysis === 'intro' ? ['series_id'] : ['series_id', 'season_number'],
            'tv_episodes' => $analysis === 'intro' ? ['series_id', 'season_id', 'retired'] : ['series_id', 'season_id', 'episode_number', 'retired'],
            'video_placements' => ['library_id', 'series_id', 'video_id', 'relative_path'],
            'library_file_index' => ['hash', 'path', 'available', 'library_id'],
            'video_placement_episode' => [],
            default => throw new \LogicException("No season belongs to {$table}."),
        };
    }

    /**
     * The keys of the named row or, for an update, of the old and the new row together.
     *
     * @param array<string, string> $keys
     */
    private static function formerKeys(array $keys, string ...$rows): string
    {
        $arrays = [];
        foreach ($keys as $name => $column) {
            $arrays[] = 'ARRAY[' . implode(', ', array_map(static fn (string $row): string => "{$row}.{$column}", $rows)) . "] AS {$name}";
        }

        return implode(', ', $arrays);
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
}
