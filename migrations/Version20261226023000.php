<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * A bulk change resolved its audience once for each changed row and again for each row that its cascades
 * deleted. The capture now leaves a cascade to the captured parent, resolves the audience of genre links,
 * recommendations and job records once per statement, and compares updated rows as typed columns.
 */
final class Version20261226023000 extends AbstractMigration
{
    /** False for the rows that a foreign key deletes or clears: its trigger runs that statement. */
    private const string NOT_CASCADED = 'pg_trigger_depth() = 0';

    /** Tables whose parents record every audience of a row before a foreign key deletes or clears it. */
    private const array ROWS_COVERED_BY_PARENTS = [
        'album_match_states' => "'{album_id,state,source,due_at,reason,checked_song_count,checked_at,best_score}', '{admin-metadata}', '{admin}'",
        'artist_album' => "'{id,artist_id,album_id,role,credited_name}', '{catalog,libraries,activity,playlists,recommendations,admin-metadata}', '{album}'",
        'artist_song' => "'{id,artist_id,song_id,role,credited_name}', '{catalog,libraries,activity,playlists,recommendations,admin-metadata}', '{song}'",
        'genre_album' => "'{id,genre_id,album_id}', '{catalog,libraries,activity,playlists,recommendations,admin-metadata}', '{album}'",
        'genre_movie' => "'{id,genre_id,movie_id}', '{catalog,libraries,activity,recommendations,admin-media,admin-metadata}', '{movie}'",
        'library_file_index' => "'{id,library_id,path,hash,size,extension,modified_at,available}', '{catalog,libraries,activity,admin-media,playlists,recommendations}', '{library}'",
        'lyrics' => "'{id,song_id,plain_lyrics,synced_lyrics,source,source_url,lrclib_id,is_instrumental,created_at}', '{lyrics,admin-metadata}', '{song}'",
        'media_activities' => "'{id,public_id,user_id,activity_type,song_id,album_id,artist_id,movie_id,play_count,last_played_at,last_platform,last_player,created_at}', '{activity,recommendations,admin-metadata}', '{user}'",
        'movie_video' => "'{id,movie_id,video_id,sort_order}', '{catalog,libraries,activity,recommendations,admin-media,admin-metadata}', '{movie}'",
        'movies' => "'{id,public_id,library_id,title,year,summary,tmdb_id,imdb_id,overview,tagline,poster_url,backdrop_url,runtime,rating,original_language,tmdb_collection_id,collection_name,locked_fields,created_at,matched_provider,provider_id,external_ids,hand_matched,release_date}', '{catalog,libraries,activity,recommendations,admin-media,admin-metadata}', '{library}'",
        'songs' => "'{id,public_id,album_id,title,path,size,mime_type,length,lyrics,track,disc,year,comment,hash,bitrate,sample_rate,channels,codec,explicit,energy,danceability,valence,acousticness,instrumentalness,liveness,spechiness,loudness,mbid,discogs_id,spotify_id,locked_fields,created_at,container_format,stream_index,matched_fields}', '{catalog,libraries,activity,playlists,recommendations,admin-metadata}', '{album}'",
    ];

    /** The same for tables that are captured per statement: the trigger function and its arguments. */
    private const array STATEMENTS_COVERED_BY_PARENTS = [
        'album_loves' => "query_live_capture_users_statement('{album_id,user_id,loved_at}', '{activity}', '{user}')",
        'artist_loves' => "query_live_capture_users_statement('{artist_id,user_id,loved_at}', '{activity}', '{user}')",
        'movie_loves' => "query_live_capture_users_statement('{movie_id,user_id,loved_at}', '{activity}', '{user}')",
        'playlist_song' => "query_live_capture_statement('{id,playlist_id,song_id,position,created_at}', '{playlists}', '{playlist}', '{playlist_id}')",
        'song_loves' => "query_live_capture_users_statement('{song_id,user_id,loved_at}', '{activity}', '{user}')",
    ];

    /** Parents whose deletion also names the family that only their skipped children named: the arguments and that family. */
    private const array PARENTS = [
        'albums' => ["'{id,public_id,library_id,title,type,mbid,discogs_id,spotify_id,year,label,catalog_number,barcode,country,language,disambiguation,annotation,locked_fields,merged_from,cover_image_id,created_at,release_mbid,matched_at}', '{catalog,libraries,activity,playlists,recommendations,admin-metadata%s}', '{library}'", ',admin-media'],
        'genres' => ["'{id,public_id,parent_id,name,slug,mbid,created_at}', '{catalog,libraries,activity,playlists,recommendations,admin-metadata%s}', '{genre}'", ',admin-media'],
        'libraries' => ["'{id,public_id,name,slug,path,type,filesystem_type,sort_order,last_scan,created_at,scan_status}', '{libraries,catalog,activity,playlists,recommendations,admin-metadata%s}', '{library-self,admin}'", ',admin-media'],
        'users' => ["'{id,public_id,name,email,email_verified_at,pending_email,created_at,roles,disabled,guest,guest_expires_at}', '{account,admin-users,activity%s}', '{self,admin}'", ',admin-metadata'],
    ];

    private const string GENRE_SONG = "'{id,genre_id,song_id,position}', '{catalog,libraries,activity,playlists,recommendations,admin-metadata}', '{song}'";

    private const string IMAGES = "'{id,path,extension,mime_type,blurhash,public_id,size,width,height,imageable_type,album_id,artist_id,playlist_id,created_at,library_id}', '{catalog,playlists,activity,admin-media}', '{image,library}'";

    private const string JOB_MONITORS = "'{id,job_uuid,job_id,name,queue,status,queued_at,started_at,finished_at,duration_microseconds,attempt,retried,progress,exception,exception_class,data,data_truncated,audit_log,created_at}', '{admin-jobs}', '{admin}'";

    private const string RECOMMENDATIONS = "'{id,public_id,user_id,name,source_type,source_id,target_type,target_id,score,position,created_at}', '{recommendations,admin-metadata}', '{recommendation,admin}'";

    public function getDescription(): string
    {
        return 'Record bulk changes once per statement and cascades once per parent';
    }

    public function up(Schema $schema): void
    {
        $this->replaceResolver();
        $this->replaceStatementFunctions();

        foreach (self::ROWS_COVERED_BY_PARENTS as $table => $arguments) {
            $this->captureRows($table, 'before', 'BEFORE UPDATE OR DELETE', $arguments, self::NOT_CASCADED);
        }
        foreach (self::STATEMENTS_COVERED_BY_PARENTS as $table => $function) {
            $this->captureStatement($table, 'delete', $function, self::NOT_CASCADED);
        }
        foreach (self::PARENTS as $table => [$arguments, $deletedFamily]) {
            // Albums are children too. A deleted image also clears their cover, but does not reach all of an album's audiences.
            $this->captureRows($table, 'before', 'BEFORE UPDATE', sprintf($arguments, ''));
            $this->captureRows($table, 'delete', 'BEFORE DELETE', sprintf($arguments, $deletedFamily), $table === 'albums' ? self::NOT_CASCADED : null);
        }

        // Artists and playlists clear their column of an image too, and do not reach all of its audiences. An album does.
        $this->captureRows('images', 'before', 'BEFORE UPDATE', self::IMAGES, self::NOT_CASCADED . ' OR OLD.album_id IS NOT DISTINCT FROM NEW.album_id');
        $this->captureRows('images', 'delete', 'BEFORE DELETE', self::IMAGES);

        // A transition table for deletes would be filled for every cascade from a song, whatever the trigger's condition.
        $this->captureRows('genre_song', 'before', 'BEFORE DELETE', self::GENRE_SONG, self::NOT_CASCADED);
        $this->captureStatement('genre_song', 'update', 'query_live_capture_songs_update(' . self::GENRE_SONG . ')');

        $this->captureRows('job_monitors', 'before', 'BEFORE UPDATE', self::JOB_MONITORS);
        $this->captureStatement('job_monitors', 'delete', 'query_live_capture_statement(' . self::JOB_MONITORS . ", '{}')");
        $this->captureRows('recommendations', 'before', 'BEFORE UPDATE', self::RECOMMENDATIONS);
        $this->captureStatement('recommendations', 'delete', 'query_live_capture_statement(' . self::RECOMMENDATIONS . ", '{user_id}')");
    }

    public function down(Schema $schema): void
    {
        // The rest stays: the functions and conditions reach everyone who needs to read again.
        $this->captureRows('genre_song', 'before', 'BEFORE UPDATE OR DELETE', self::GENRE_SONG);
        $this->addSql('DROP TRIGGER query_capture_update ON genre_song');
        $this->addSql('DROP FUNCTION query_live_capture_songs_update()');
        // The migration that created query_live_capture_statement() can drop it only once no table but its own uses it.
        foreach (['job_monitors' => self::JOB_MONITORS, 'recommendations' => self::RECOMMENDATIONS] as $table => $arguments) {
            $this->addSql('DROP TRIGGER query_capture_delete ON ' . $table);
            $this->captureRows($table, 'before', 'BEFORE UPDATE OR DELETE', $arguments);
        }
    }

    private function captureRows(string $table, string $name, string $events, string $arguments, ?string $condition = null): void
    {
        $this->addSql(sprintf(
            'CREATE OR REPLACE TRIGGER query_capture_%s %s ON %s FOR EACH ROW %sEXECUTE FUNCTION query_live_capture_row(%s)',
            $name,
            $events,
            $table,
            $condition === null ? '' : "WHEN ({$condition}) ",
            $arguments,
        ));
    }

    private function captureStatement(string $table, string $event, string $function, ?string $condition = null): void
    {
        $this->addSql(sprintf(
            'CREATE OR REPLACE TRIGGER query_capture_%s AFTER %s ON %s REFERENCING %s FOR EACH STATEMENT %sEXECUTE FUNCTION %s',
            $event,
            strtoupper($event),
            $table,
            $event === 'delete' ? 'OLD TABLE AS query_old_rows' : 'OLD TABLE AS query_old_rows NEW TABLE AS query_new_rows',
            $condition === null ? '' : "WHEN ({$condition}) ",
            $function,
        ));
    }

    private function replaceResolver(): void
    {
        // The columns are text, and the cast of an id that is no UUID would fail the write that names it.
        $this->addSql(<<<'SQL'
            CREATE OR REPLACE FUNCTION query_live_entity_libraries(entity_type text, entity_id text) RETURNS TABLE(scope_id text)
                LANGUAGE sql STABLE
                AS $$
                SELECT q.scope_id FROM query_live_libraries(
                    CASE WHEN entity_type IN ('song','album','artist','movie','video') AND pg_input_is_valid(entity_id,'uuid') THEN entity_type END,
                    jsonb_build_object('id',entity_id,'song_id',entity_id,'album_id',entity_id,'movie_id',entity_id)) q
            $$
            SQL);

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
                        RETURN QUERY SELECT 'activity'::text,'user'::text,a.user_id::text FROM media_activities a WHERE a.artist_id=ANY(artist_ids)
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

        $this->addSql(<<<'SQL'
            CREATE OR REPLACE FUNCTION query_live_capture(source_table text, row_data jsonb, families text[], routes text[]) RETURNS TABLE(family text, scope_kind text, scope_id text)
                LANGUAGE plpgsql
                SET plan_cache_mode = 'force_generic_plan'
                AS $_$
            DECLARE
                library_ids text[];
                playlist_ids uuid[] := ARRAY[]::uuid[];
                user_ids text[] := ARRAY[]::text[];
                song_ids uuid[] := ARRAY[]::uuid[];
                album_ids uuid[] := ARRAY[]::uuid[];
                artist_ids uuid[] := ARRAY[]::uuid[];
                movie_ids uuid[] := ARRAY[]::uuid[];
                token uuid;
                family_name text;
            BEGIN
                FOREACH family_name IN ARRAY families LOOP
                    IF family_name LIKE 'admin-%' THEN
                        family:=family_name; scope_kind:='admin'; scope_id:='*';
                        RETURN NEXT;
                    END IF;
                END LOOP;
                families:=ARRAY(SELECT f FROM unnest(families) f WHERE f NOT LIKE 'admin-%');
                IF cardinality(families)=0 THEN RETURN; END IF;

                SELECT coalesce(array_agg(DISTINCT q.scope_id) FILTER (WHERE q.scope_id IS NOT NULL), ARRAY[]::text[])
                INTO library_ids FROM unnest(routes) r CROSS JOIN LATERAL query_live_libraries(r,row_data) q;

                IF 'playlist'=ANY(routes) OR 'image'=ANY(routes) THEN
                    playlist_ids:=array_append(playlist_ids,nullif(row_data->>'playlist_id','')::uuid);
                END IF;
                IF 'playlist-self'=ANY(routes) THEN
                    playlist_ids:=array_append(playlist_ids,nullif(row_data->>'id','')::uuid);
                END IF;
                playlist_ids:=array_remove(playlist_ids,NULL);

                IF 'user'=ANY(routes) OR 'recommendation'=ANY(routes) OR source_table='playlists' THEN
                    user_ids:=array_append(user_ids,row_data->>'user_id');
                END IF;
                IF 'self'=ANY(routes) THEN user_ids:=array_append(user_ids,row_data->>'id'); END IF;
                IF 'transcode-owner'=ANY(routes) THEN user_ids:=array_append(user_ids,row_data->>'owner_user_id'); END IF;
                IF 'token'=ANY(routes) OR 'refresh-token'=ANY(routes) THEN
                    token:=nullif(row_data->>CASE WHEN 'token'=ANY(routes) THEN 'token_id' ELSE 'access_token_id' END,'')::uuid;
                    user_ids:=user_ids||ARRAY(SELECT t.user_id::text FROM oauth_access_tokens t WHERE t.id=token);
                END IF;
                IF cardinality(playlist_ids)>0 THEN
                    user_ids:=user_ids||ARRAY(SELECT p.user_id::text FROM playlists p WHERE p.id=ANY(playlist_ids))
                        ||ARRAY(SELECT c.user_id::text FROM playlist_collaborators c WHERE c.playlist_id=ANY(playlist_ids));
                END IF;
                user_ids:=array_remove(user_ids,NULL);

                RETURN QUERY SELECT f,'user'::text,u FROM unnest(families) f CROSS JOIN unnest(user_ids) u
                    UNION ALL SELECT f,'library',l FROM unnest(families) f CROSS JOIN unnest(library_ids) l WHERE f IN ('catalog','libraries','lyrics')
                    UNION ALL SELECT f,'playlist',p::text FROM unnest(families) f CROSS JOIN unnest(playlist_ids) p WHERE f IN ('catalog','playlists')
                    UNION ALL SELECT f,'global','*' FROM unnest(families) f WHERE 'public'=ANY(routes);

                IF source_table='recommendations' AND row_data ? 'source_type' AND row_data->>'user_id' IS NULL THEN
                    RETURN QUERY SELECT 'recommendations'::text,'user'::text,reader.scope_id FROM query_live_recommendation_readers(row_data->>'source_type',row_data->>'source_id',row_data->>'target_type',row_data->>'target_id') reader;
                ELSIF source_table IN ('recommendations','recommendation_jobs','system_settings') AND row_data->>'user_id' IS NULL THEN
                    RETURN QUERY SELECT 'recommendations'::text,'user'::text,u.id::text FROM users u
                        WHERE u.roles ?| ARRAY['ROLE_ADMIN', 'ROLE_SUPER_ADMIN'] OR EXISTS(SELECT 1 FROM user_library_access a WHERE a.user_id=u.id) OR EXISTS(SELECT 1 FROM recommendations r WHERE r.user_id=u.id);
                ELSIF source_table='libraries' THEN
                    -- Every member with a row that can name an item: finding those that name an item of this library reads all its songs.
                    RETURN QUERY SELECT 'activity'::text,'user'::text,m.user_id::text FROM (
                            SELECT a.user_id FROM media_activities a UNION SELECT l.user_id FROM song_loves l UNION SELECT l.user_id FROM album_loves l
                            UNION SELECT l.user_id FROM artist_loves l UNION SELECT l.user_id FROM movie_loves l) m
                        UNION ALL SELECT 'playlists','user',m.user_id::text FROM (SELECT p.user_id FROM playlists p UNION SELECT c.user_id FROM playlist_collaborators c) m
                        UNION ALL SELECT DISTINCT 'recommendations','user',r.user_id::text FROM recommendations r WHERE r.user_id IS NOT NULL;
                    RETURN;
                END IF;

                IF NOT families && ARRAY['activity','playlists','recommendations']
                    OR (cardinality(library_ids)=0 AND source_table NOT IN ('songs','albums','artists','movies')) THEN
                    RETURN;
                END IF;
                -- Resolve dependent owners while the old relationships are still present.
                CASE source_table
                WHEN 'songs' THEN
                    song_ids:=ARRAY[(row_data->>'id')::uuid];
                WHEN 'albums' THEN
                    song_ids:=ARRAY(SELECT s.id FROM songs s WHERE s.album_id=(row_data->>'id')::uuid);
                WHEN 'artist_album', 'genre_album' THEN
                    song_ids:=ARRAY(SELECT s.id FROM songs s WHERE s.album_id=(row_data->>'album_id')::uuid);
                WHEN 'artist_song', 'genre_song', 'lyrics' THEN
                    song_ids:=ARRAY(SELECT s.id FROM songs s WHERE s.id=(row_data->>'song_id')::uuid);
                WHEN 'artists' THEN
                    song_ids:=ARRAY(SELECT ar.song_id FROM artist_song ar WHERE ar.artist_id=(row_data->>'id')::uuid
                        UNION SELECT s.id FROM artist_album ar JOIN songs s ON s.album_id=ar.album_id WHERE ar.artist_id=(row_data->>'id')::uuid);
                    album_ids:=ARRAY(SELECT ar.album_id FROM artist_album ar WHERE ar.artist_id=(row_data->>'id')::uuid);
                WHEN 'genres' THEN
                    song_ids:=ARRAY(SELECT g.song_id FROM genre_song g WHERE g.genre_id=(row_data->>'id')::uuid
                        UNION SELECT s.id FROM genre_album g JOIN songs s ON s.album_id=g.album_id WHERE g.genre_id=(row_data->>'id')::uuid);
                    album_ids:=ARRAY(SELECT g.album_id FROM genre_album g WHERE g.genre_id=(row_data->>'id')::uuid);
                    movie_ids:=ARRAY(SELECT g.movie_id FROM genre_movie g WHERE g.genre_id=(row_data->>'id')::uuid);
                WHEN 'images' THEN
                    song_ids:=ARRAY(
                        SELECT s.id FROM songs s WHERE s.album_id=nullif(row_data->>'album_id','')::uuid
                        UNION SELECT s.id FROM albums a JOIN songs s ON s.album_id=a.id WHERE a.cover_image_id=(row_data->>'id')::uuid
                        UNION SELECT ar.song_id FROM artist_song ar WHERE ar.artist_id=nullif(row_data->>'artist_id','')::uuid
                        UNION SELECT ar.song_id FROM artists a JOIN artist_song ar ON ar.artist_id=a.id WHERE a.cover_image_id=(row_data->>'id')::uuid
                        UNION SELECT s.id FROM artist_album ar JOIN songs s ON s.album_id=ar.album_id WHERE ar.artist_id=nullif(row_data->>'artist_id','')::uuid
                        UNION SELECT s.id FROM artists a JOIN artist_album ar ON ar.artist_id=a.id JOIN songs s ON s.album_id=ar.album_id WHERE a.cover_image_id=(row_data->>'id')::uuid);
                WHEN 'library_file_index' THEN
                    song_ids:=ARRAY(SELECT s.id FROM songs s JOIN albums a ON a.id=s.album_id WHERE s.path=row_data->>'path' AND a.library_id=(row_data->>'library_id')::uuid);
                WHEN 'movies' THEN
                    movie_ids:=ARRAY[(row_data->>'id')::uuid];
                WHEN 'movie_video', 'genre_movie' THEN
                    movie_ids:=ARRAY(SELECT m.id FROM movies m WHERE m.id=(row_data->>'movie_id')::uuid);
                WHEN 'videos' THEN
                    movie_ids:=ARRAY(SELECT mv.movie_id FROM movie_video mv WHERE mv.video_id=(row_data->>'id')::uuid);
                WHEN 'movie_collections' THEN
                    movie_ids:=ARRAY(SELECT m.id FROM movies m WHERE m.tmdb_collection_id=(row_data->>'tmdb_collection_id')::integer);
                ELSE NULL;
                END CASE;
                IF source_table='albums' THEN
                    album_ids:=ARRAY[(row_data->>'id')::uuid];
                ELSIF source_table IN ('songs','artist_album','genre_album','images') THEN
                    album_ids:=array_remove(ARRAY[nullif(row_data->>'album_id','')::uuid],NULL);
                END IF;
                IF source_table='artists' THEN
                    artist_ids:=ARRAY[(row_data->>'id')::uuid];
                ELSIF source_table IN ('artist_song','artist_album','images') THEN
                    artist_ids:=array_remove(ARRAY[nullif(row_data->>'artist_id','')::uuid],NULL);
                END IF;
                -- A reader of a shared recommendation can read both its libraries, so the catalog scopes above reach all of them.
                RETURN QUERY SELECT d.family,d.scope_kind,d.scope_id
                    FROM query_live_dependents(families,NOT ('catalog'=ANY(families) AND cardinality(library_ids)>0),song_ids,album_ids,artist_ids,movie_ids) d;
            END;
            $_$
            SQL);
    }

    private function replaceStatementFunctions(): void
    {
        $this->addSql(<<<'SQL'
            CREATE OR REPLACE FUNCTION query_live_changed_rows(relevant text[]) RETURNS text
                LANGUAGE sql IMMUTABLE
                AS $$
                SELECT format('(SELECT %1$s FROM query_old_rows EXCEPT SELECT %1$s FROM query_new_rows) UNION ALL (SELECT %1$s FROM query_new_rows EXCEPT SELECT %1$s FROM query_old_rows)', string_agg(quote_ident(c),','))
                FROM unnest(relevant) c
            $$
            SQL);

        $this->addSql(<<<'SQL'
            CREATE OR REPLACE FUNCTION query_live_capture_statement() RETURNS trigger
                LANGUAGE plpgsql
                AS $_$
            DECLARE
                changed text := CASE TG_OP WHEN 'INSERT' THEN 'query_new_rows' WHEN 'DELETE' THEN 'query_old_rows' ELSE '('||query_live_changed_rows(TG_ARGV[0]::text[])||') changed' END;
                audience text := (SELECT string_agg(format('%1$L,%1$I',c),',') FROM unnest(TG_ARGV[3]::text[]) c);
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

        $this->addSql(<<<'SQL'
            CREATE FUNCTION query_live_capture_songs_update() RETURNS trigger
                LANGUAGE plpgsql
                SET plan_cache_mode = 'force_generic_plan'
                AS $_$
            DECLARE
                families text[] := TG_ARGV[1]::text[];
                song_ids uuid[];
            BEGIN
                EXECUTE 'SELECT array_agg(DISTINCT song_id) FROM ('||query_live_changed_rows(TG_ARGV[0]::text[])||') changed' INTO song_ids;
                IF song_ids IS NOT NULL THEN
                    INSERT INTO query_change_inbox(family,scope_kind,scope_id)
                    SELECT f,'admin','*' FROM unnest(families) f WHERE f LIKE 'admin-%'
                    UNION SELECT f,'library',a.library_id::text FROM (SELECT DISTINCT s.album_id FROM songs s WHERE s.id=ANY(song_ids)) s
                        JOIN albums a ON a.id=s.album_id CROSS JOIN unnest(families) f WHERE f IN ('catalog','libraries','lyrics')
                    UNION SELECT d.family,d.scope_kind,d.scope_id FROM query_live_dependents(families,false,song_ids,ARRAY[]::uuid[],ARRAY[]::uuid[],ARRAY[]::uuid[]) d;
                END IF;
                RETURN NULL;
            END;
            $_$
            SQL);

        $this->addSql(<<<'SQL'
            CREATE OR REPLACE FUNCTION query_live_capture_users_statement() RETURNS trigger
                LANGUAGE plpgsql
                AS $_$
            DECLARE
                principal text;
                family_name text;
                changed text := CASE TG_OP WHEN 'INSERT' THEN 'query_new_rows' WHEN 'DELETE' THEN 'query_old_rows' ELSE '('||query_live_changed_rows(TG_ARGV[0]::text[])||') changed' END;
            BEGIN
                FOR principal IN EXECUTE 'SELECT DISTINCT user_id::text FROM '||changed LOOP
                    IF principal IS NOT NULL THEN
                        FOREACH family_name IN ARRAY TG_ARGV[1]::text[] LOOP
                            INSERT INTO query_change_inbox(family,scope_kind,scope_id) VALUES(family_name,'user',principal);
                        END LOOP;
                    END IF;
                END LOOP;
                RETURN NULL;
            END;
            $_$
            SQL);
    }
}
