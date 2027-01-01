<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Merging an artist resolved everyone who had ever played the artist once for each moved credit, and plays and loves
 * of these titles waited for it. Songs, credits, plays, podcast episodes and moved recommendations are now captured once
 * per statement. The listeners of an artist are found with an index probe for each listener, not by reading every play.
 */
final class Version20270101183000 extends AbstractMigration
{
    /** False for the rows that a foreign key deletes or clears, whose audiences the parent's capture records. */
    private const string NOT_CASCADED = 'pg_trigger_depth() = 0';

    private const string CATALOG_FAMILIES = "'{catalog,libraries,activity,playlists,recommendations,admin-metadata}'";

    /** Tables that had one row trigger for inserts and one for updates and deletes, and whose parents record the deletes of their cascades. */
    private const array ROW_CAPTURES = [
        'artist_album' => "'{id,artist_id,album_id,role,credited_name}', " . self::CATALOG_FAMILIES . ", '{album}'",
        'artist_song' => "'{id,artist_id,song_id,role,credited_name}', " . self::CATALOG_FAMILIES . ", '{song}'",
        'media_activities' => "'{id,public_id,user_id,activity_type,song_id,album_id,artist_id,movie_id,play_count,last_played_at,last_platform,last_player,created_at}', '{activity,recommendations,admin-metadata}', '{user}'",
        'songs' => "'{id,public_id,album_id,title,path,size,mime_type,length,lyrics,track,disc,year,comment,hash,bitrate,sample_rate,channels,codec,explicit,energy,danceability,valence,acousticness,instrumentalness,liveness,spechiness,loudness,mbid,discogs_id,spotify_id,locked_fields,created_at,container_format,stream_index,matched_fields}', " . self::CATALOG_FAMILIES . ", '{album}'",
    ];

    private const string ALBUM_MATCH_STATES = "'{album_id,state,source,due_at,reason,checked_song_count,checked_at,best_score}', '{admin-metadata}', '{admin}'";

    private const string PODCAST_EPISODES = "'{id,public_id,show_id,library_id,path,relative_path,hash,size,condition,length_ms,codec,stream_index,channels,title,published_at,published_on,date_source,season,number,description,guid,locked_fields,cover_image_id,created_at}', '{catalog}', '{library}'";

    private const string RECOMMENDATIONS = "'{id,public_id,user_id,name,source_type,source_id,target_type,target_id,score,position,created_at}', '{recommendations,admin-metadata}', '{recommendation,admin}'";

    public function getDescription(): string
    {
        return 'Record changed songs, credits and plays once per statement';
    }

    public function up(Schema $schema): void
    {
        // Dropping an index or a trigger excludes readers until the migration commits, so that comes last.
        $this->addSql('CREATE INDEX idx_media_activities_artist_id_user_id ON media_activities (artist_id, user_id)');
        $this->replaceDependents();
        $this->replaceStatementFunctions();

        foreach (self::ROW_CAPTURES as $table => $arguments) {
            $function = $table === 'media_activities' ? 'query_live_capture_users_statement' : 'query_live_capture_songs_statement';
            // The foreign keys have taken a deleted song from its plays and playlists before a statement trigger runs.
            foreach ($table === 'songs' ? ['insert', 'update'] : ['insert', 'update', 'delete'] as $event) {
                $this->captureStatement($table, $event, "{$function}({$arguments})", $event !== 'insert');
            }
        }
        $this->captureRows('songs', 'delete', 'BEFORE DELETE', self::ROW_CAPTURES['songs'], true);

        // An import writes many episodes in one statement; nothing deletes that many yet.
        foreach (['insert', 'update'] as $event) {
            $this->captureStatement('podcast_episodes', $event, 'query_live_capture_statement(' . self::PODCAST_EPISODES . ", '{library_id}')");
        }
        $this->captureStatement('recommendations', 'update', 'query_live_capture_statement(' . self::RECOMMENDATIONS . ", '{user_id,source_type,source_id,target_type,target_id}')");
        $this->captureRows('album_match_states', 'before', 'BEFORE UPDATE', self::ALBUM_MATCH_STATES, true);
        $this->captureStatement('album_match_states', 'delete', 'query_live_capture_statement(' . self::ALBUM_MATCH_STATES . ", '{}')", true);

        foreach ([...array_keys(self::ROW_CAPTURES), 'recommendations'] as $table) {
            $this->addSql('DROP TRIGGER query_capture_before ON ' . $table);
        }
        $this->addSql('DROP INDEX idx_media_activities_artist_id');
    }

    public function down(Schema $schema): void
    {
        // The functions stay as they are: they reach the same readers.
        $this->addSql('ALTER FUNCTION query_live_capture_songs_statement() RENAME TO query_live_capture_songs_update');
        $this->addSql('CREATE INDEX idx_media_activities_artist_id ON media_activities (artist_id)');
        foreach (self::ROW_CAPTURES as $table => $arguments) {
            $this->captureRows($table, 'before', 'BEFORE UPDATE OR DELETE', $arguments, true);
            $this->captureRows($table, 'insert', 'AFTER INSERT', $arguments);
        }
        $this->captureRows('podcast_episodes', 'insert', 'AFTER INSERT', self::PODCAST_EPISODES);
        $this->captureRows('podcast_episodes', 'update', 'BEFORE UPDATE', self::PODCAST_EPISODES);
        $this->captureRows('recommendations', 'before', 'BEFORE UPDATE', self::RECOMMENDATIONS);
        $this->captureRows('album_match_states', 'before', 'BEFORE UPDATE OR DELETE', self::ALBUM_MATCH_STATES, true);

        foreach (array_keys(self::ROW_CAPTURES) as $table) {
            $this->addSql('DROP TRIGGER query_capture_update ON ' . $table);
            $this->addSql('DROP TRIGGER query_capture_delete ON ' . $table);
        }
        $this->addSql('DROP TRIGGER query_capture_update ON recommendations');
        $this->addSql('DROP TRIGGER query_capture_delete ON album_match_states');
        $this->addSql('DROP INDEX idx_media_activities_artist_id_user_id');
    }

    private function captureRows(string $table, string $name, string $events, string $arguments, bool $notCascaded = false): void
    {
        $this->addSql(sprintf(
            'CREATE OR REPLACE TRIGGER query_capture_%s %s ON %s FOR EACH ROW %sEXECUTE FUNCTION query_live_capture_row(%s)',
            $name,
            $events,
            $table,
            $notCascaded ? 'WHEN (' . self::NOT_CASCADED . ') ' : '',
            $arguments,
        ));
    }

    private function captureStatement(string $table, string $event, string $function, bool $notCascaded = false): void
    {
        $this->addSql(sprintf(
            'CREATE OR REPLACE TRIGGER query_capture_%s AFTER %s ON %s REFERENCING %s FOR EACH STATEMENT %sEXECUTE FUNCTION %s',
            $event,
            strtoupper($event),
            $table,
            match ($event) {
                'insert' => 'NEW TABLE AS query_new_rows',
                'update' => 'OLD TABLE AS query_old_rows NEW TABLE AS query_new_rows',
                'delete' => 'OLD TABLE AS query_old_rows',
            },
            $notCascaded ? 'WHEN (' . self::NOT_CASCADED . ') ' : '',
            $function,
        ));
    }

    private function replaceDependents(): void
    {
        $this->addSql(<<<'SQL'
            CREATE OR REPLACE FUNCTION query_live_dependents(families text[], shared boolean, song_ids uuid[], album_ids uuid[], artist_ids uuid[], movie_ids uuid[]) RETURNS TABLE(family text, scope_kind text, scope_id text)
                LANGUAGE plpgsql STABLE
                AS $$
            BEGIN
                IF cardinality(song_ids)>0 THEN
                    album_ids:=album_ids||ARRAY(SELECT DISTINCT s.album_id FROM songs s WHERE s.id=ANY(song_ids));
                    artist_ids:=artist_ids||ARRAY(SELECT DISTINCT ar.artist_id FROM artist_song ar WHERE ar.song_id=ANY(song_ids));
                END IF;
                IF cardinality(album_ids)>0 THEN
                    artist_ids:=artist_ids||ARRAY(SELECT DISTINCT ar.artist_id FROM artist_album ar WHERE ar.album_id=ANY(album_ids));
                END IF;

                IF 'activity'=ANY(families) THEN
                    IF cardinality(song_ids)>0 THEN
                        RETURN QUERY SELECT 'activity'::text,'user'::text,a.user_id::text FROM media_activities a WHERE a.song_id=ANY(song_ids)
                            UNION SELECT 'activity','user',l.user_id::text FROM song_loves l WHERE l.song_id=ANY(song_ids);
                    END IF;
                    IF cardinality(album_ids)>0 THEN
                        RETURN QUERY SELECT 'activity'::text,'user'::text,a.user_id::text FROM media_activities a WHERE a.album_id=ANY(album_ids)
                            UNION SELECT 'activity','user',l.user_id::text FROM album_loves l WHERE l.album_id=ANY(album_ids);
                    END IF;
                    IF cardinality(artist_ids)>0 THEN
                        -- An artist has far more plays than listeners: each step finds the next listener in the index. Only the index on
                        -- both columns has this order. With a condition on the artist and the order of the member alone, PostgreSQL may
                        -- look for the artist in the index that starts with the member, which reads every play for an artist without any.
                        RETURN QUERY WITH RECURSIVE steps(artist_id,user_id) AS (
                                SELECT DISTINCT i,'00000000-0000-0000-0000-000000000000'::uuid FROM unnest(artist_ids) i
                                UNION ALL SELECT p.artist_id,n.user_id FROM steps p CROSS JOIN LATERAL (
                                    SELECT a.artist_id,a.user_id FROM media_activities a WHERE (a.artist_id,a.user_id)>(p.artist_id,p.user_id) ORDER BY a.artist_id,a.user_id LIMIT 1) n
                                WHERE n.artist_id=p.artist_id
                            )
                            SELECT 'activity'::text,'user'::text,p.user_id::text FROM steps p WHERE p.user_id<>'00000000-0000-0000-0000-000000000000'
                            UNION SELECT 'activity','user',l.user_id::text FROM artist_loves l WHERE l.artist_id=ANY(artist_ids);
                    END IF;
                    IF cardinality(movie_ids)>0 THEN
                        RETURN QUERY SELECT 'activity'::text,'user'::text,a.user_id::text FROM media_activities a WHERE a.movie_id=ANY(movie_ids)
                            UNION SELECT 'activity','user',l.user_id::text FROM movie_loves l WHERE l.movie_id=ANY(movie_ids);
                    END IF;
                END IF;
                IF 'playlists'=ANY(families) AND cardinality(song_ids)>0 THEN
                    RETURN QUERY WITH holding AS MATERIALIZED (SELECT DISTINCT ps.playlist_id FROM playlist_song ps WHERE ps.song_id=ANY(song_ids))
                        SELECT 'playlists'::text,'playlist'::text,h.playlist_id::text FROM holding h
                        UNION SELECT 'playlists','user',p.user_id::text FROM holding h JOIN playlists p ON p.id=h.playlist_id
                        UNION SELECT 'playlists','user',c.user_id::text FROM holding h JOIN playlist_collaborators c ON c.playlist_id=h.playlist_id;
                END IF;
                IF 'recommendations'=ANY(families) THEN
                    IF cardinality(song_ids)>0 THEN
                        RETURN QUERY SELECT DISTINCT 'recommendations'::text,'user'::text,a.user_id::text FROM media_activities a WHERE a.song_id=ANY(song_ids);
                    END IF;
                    IF cardinality(song_ids||album_ids||artist_ids||movie_ids)>0 THEN
                        RETURN QUERY WITH named(kind,id) AS (
                                SELECT 'song',i::text FROM unnest(song_ids) i UNION ALL SELECT 'album',i::text FROM unnest(album_ids) i
                                UNION ALL SELECT 'artist',i::text FROM unnest(artist_ids) i UNION ALL SELECT 'movie',i::text FROM unnest(movie_ids) i
                            ), naming AS MATERIALIZED (
                                SELECT r.user_id,r.source_type,r.source_id,r.target_type,r.target_id FROM named n JOIN recommendations r ON r.source_type=n.kind AND r.source_id=n.id WHERE shared OR r.user_id IS NOT NULL
                                UNION SELECT r.user_id,r.source_type,r.source_id,r.target_type,r.target_id FROM named n JOIN recommendations r ON r.target_type=n.kind AND r.target_id=n.id WHERE shared OR r.user_id IS NOT NULL
                            )
                            SELECT 'recommendations'::text,'user'::text,r.user_id::text FROM naming r WHERE r.user_id IS NOT NULL
                            UNION SELECT 'recommendations','user',reader.scope_id FROM naming r CROSS JOIN LATERAL query_live_recommendation_readers(r.source_type,r.source_id,r.target_type,r.target_id) reader WHERE r.user_id IS NULL;
                    END IF;
                END IF;
            END;
            $$
            SQL);
    }

    private function replaceStatementFunctions(): void
    {
        // down() leaves the functions that replace it.
        $this->addSql('DROP FUNCTION IF EXISTS query_live_changed_rows(text[])');
        // Whole rows are compared as one value: PostgreSQL plans the statement anew each time, and EXCEPT over the 35 columns of a song takes it 2 ms.
        $this->addSql(<<<'SQL'
            CREATE OR REPLACE FUNCTION query_live_changed_rows(relevant text[], named text[]) RETURNS text
                LANGUAGE sql IMMUTABLE
                AS $$
                SELECT format('(SELECT %1$s FROM (SELECT ROW(%2$s) relevant,%1$s,1 side FROM query_old_rows UNION ALL SELECT ROW(%2$s),%1$s,-1 FROM query_new_rows) compared GROUP BY relevant,%1$s HAVING sum(side)<>0) changed',
                    (SELECT string_agg(quote_ident(c),',') FROM unnest(named) c),(SELECT string_agg(quote_ident(c),',') FROM unnest(relevant) c))
            $$
            SQL);

        $this->addSql(<<<'SQL'
            CREATE OR REPLACE FUNCTION query_live_capture_statement() RETURNS trigger
                LANGUAGE plpgsql
                AS $_$
            DECLARE
                named text[] := TG_ARGV[3]::text[];
                changed text := CASE TG_OP WHEN 'INSERT' THEN 'query_new_rows' WHEN 'DELETE' THEN 'query_old_rows' ELSE query_live_changed_rows(TG_ARGV[0]::text[],named) END;
                audience text := (SELECT string_agg(format('%1$L,%1$I',c),',') FROM unnest(named) c);
            BEGIN
                EXECUTE format('INSERT INTO query_change_inbox(family,scope_kind,scope_id)
                    SELECT DISTINCT resolved.family,resolved.scope_kind,resolved.scope_id
                    FROM (SELECT DISTINCT jsonb_build_object(%s) audience FROM %s) audiences
                    CROSS JOIN LATERAL query_live_capture($1,audience,$2,$3) resolved',audience,changed)
                USING TG_TABLE_NAME,TG_ARGV[1]::text[],TG_ARGV[2]::text[];
                RETURN NULL;
            END;
            $_$
            SQL);

        // The rows name songs, albums and artists, and the tables hold whom these reach. An artist or album that a row
        // named before the statement is among its old values, so the tables may hold the new state already.
        $this->addSql('ALTER FUNCTION query_live_capture_songs_update() RENAME TO query_live_capture_songs_statement');
        $this->addSql(<<<'SQL'
            CREATE OR REPLACE FUNCTION query_live_capture_songs_statement() RETURNS trigger
                LANGUAGE plpgsql
                SET plan_cache_mode = 'force_generic_plan'
                AS $_$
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
                UNION SELECT d.family,d.scope_kind,d.scope_id FROM query_live_dependents(families,false,song_ids,album_ids,coalesce(artist_ids,ARRAY[]::uuid[]),ARRAY[]::uuid[]) d;
                RETURN NULL;
            END;
            $_$
            SQL);

        $this->addSql(<<<'SQL'
            CREATE OR REPLACE FUNCTION query_live_capture_users_statement() RETURNS trigger
                LANGUAGE plpgsql
                AS $_$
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
                    UNION ALL SELECT f,'admin','*' FROM unnest(families) f WHERE f LIKE 'admin-%';
                END IF;
                RETURN NULL;
            END;
            $_$
            SQL);
    }
}
