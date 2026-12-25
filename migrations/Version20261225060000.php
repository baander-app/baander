<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The capture of one row ran every query of every source and family, planned anew each time. It now
 * runs only the queries that can find something for the row, each on one index and with a cached plan.
 */
final class Version20261225060000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Resolve the audience of a changed row with fewer queries';
    }

    public function up(Schema $schema): void
    {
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

                -- Resolve dependent owners while the old relationships are still present.
                IF families && ARRAY['activity','playlists','recommendations']
                    AND (cardinality(library_ids)>0 OR source_table IN ('songs','albums','artists','movies')) THEN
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
                    WHEN 'genres' THEN
                        song_ids:=ARRAY(SELECT g.song_id FROM genre_song g WHERE g.genre_id=(row_data->>'id')::uuid
                            UNION SELECT s.id FROM genre_album g JOIN songs s ON s.album_id=g.album_id WHERE g.genre_id=(row_data->>'id')::uuid);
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
                    WHEN 'libraries' THEN
                        song_ids:=ARRAY(SELECT s.id FROM albums a JOIN songs s ON s.album_id=a.id WHERE a.library_id=(row_data->>'id')::uuid);
                        movie_ids:=ARRAY(SELECT m.id FROM movies m WHERE m.library_id=(row_data->>'id')::uuid);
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

                    IF cardinality(song_ids)>0 THEN
                        album_ids:=ARRAY(SELECT DISTINCT s.album_id FROM songs s WHERE s.id=ANY(song_ids));
                        artist_ids:=ARRAY(SELECT DISTINCT ar.artist_id FROM artist_song ar WHERE ar.song_id=ANY(song_ids));
                    END IF;
                    IF source_table='albums' THEN
                        album_ids:=array_append(album_ids,(row_data->>'id')::uuid);
                    ELSIF source_table IN ('songs','artist_album','genre_album','images') THEN
                        album_ids:=array_remove(array_append(album_ids,nullif(row_data->>'album_id','')::uuid),NULL);
                    END IF;
                    IF cardinality(album_ids)>0 THEN
                        artist_ids:=artist_ids||ARRAY(SELECT DISTINCT ar.artist_id FROM artist_album ar WHERE ar.album_id=ANY(album_ids));
                    END IF;
                    IF source_table='artists' THEN
                        artist_ids:=array_append(artist_ids,(row_data->>'id')::uuid);
                    ELSIF source_table IN ('artist_song','artist_album','images') THEN
                        artist_ids:=array_remove(array_append(artist_ids,nullif(row_data->>'artist_id','')::uuid),NULL);
                    END IF;
                END IF;

                FOREACH family_name IN ARRAY families LOOP
                    RETURN QUERY SELECT family_name,'user'::text,unnest(user_ids);
                    IF family_name IN ('catalog','libraries','lyrics') THEN
                        RETURN QUERY SELECT family_name,'library'::text,unnest(library_ids);
                    END IF;
                    IF family_name IN ('catalog','playlists') THEN
                        RETURN QUERY SELECT family_name,'playlist'::text,unnest(playlist_ids)::text;
                    END IF;
                    IF 'public'=ANY(routes) THEN
                        RETURN QUERY SELECT family_name,'global'::text,'*'::text;
                    END IF;

                    IF family_name='activity' THEN
                        IF cardinality(song_ids)>0 THEN
                            RETURN QUERY SELECT family_name,'user'::text,a.user_id::text FROM media_activities a WHERE a.song_id=ANY(song_ids)
                                UNION SELECT family_name,'user',l.user_id::text FROM song_loves l WHERE l.song_id=ANY(song_ids);
                        END IF;
                        IF cardinality(album_ids)>0 THEN
                            RETURN QUERY SELECT family_name,'user'::text,a.user_id::text FROM media_activities a WHERE a.album_id=ANY(album_ids)
                                UNION SELECT family_name,'user',l.user_id::text FROM album_loves l WHERE l.album_id=ANY(album_ids);
                        END IF;
                        IF cardinality(artist_ids)>0 THEN
                            RETURN QUERY SELECT family_name,'user'::text,a.user_id::text FROM media_activities a WHERE a.artist_id=ANY(artist_ids)
                                UNION SELECT family_name,'user',l.user_id::text FROM artist_loves l WHERE l.artist_id=ANY(artist_ids);
                        END IF;
                        IF cardinality(movie_ids)>0 THEN
                            RETURN QUERY SELECT family_name,'user'::text,a.user_id::text FROM media_activities a WHERE a.movie_id=ANY(movie_ids)
                                UNION SELECT family_name,'user',l.user_id::text FROM movie_loves l WHERE l.movie_id=ANY(movie_ids);
                        END IF;
                    ELSIF family_name='playlists' AND cardinality(song_ids)>0 THEN
                        RETURN QUERY WITH holding AS MATERIALIZED (SELECT DISTINCT ps.playlist_id FROM playlist_song ps WHERE ps.song_id=ANY(song_ids))
                            SELECT family_name,'playlist'::text,h.playlist_id::text FROM holding h
                            UNION SELECT family_name,'user',p.user_id::text FROM holding h JOIN playlists p ON p.id=h.playlist_id
                            UNION SELECT family_name,'user',c.user_id::text FROM holding h JOIN playlist_collaborators c ON c.playlist_id=h.playlist_id;
                    ELSIF family_name='recommendations' THEN
                        IF cardinality(song_ids)>0 THEN
                            RETURN QUERY SELECT DISTINCT family_name,'user'::text,a.user_id::text FROM media_activities a WHERE a.song_id=ANY(song_ids);
                        END IF;
                        IF cardinality(song_ids||album_ids||artist_ids||movie_ids)>0 THEN
                            RETURN QUERY WITH named(kind,id) AS (
                                    SELECT 'song',i::text FROM unnest(song_ids) i UNION ALL SELECT 'album',i::text FROM unnest(album_ids) i
                                    UNION ALL SELECT 'artist',i::text FROM unnest(artist_ids) i UNION ALL SELECT 'movie',i::text FROM unnest(movie_ids) i
                                ), naming AS MATERIALIZED (
                                    SELECT r.user_id,r.source_type,r.source_id,r.target_type,r.target_id FROM named n JOIN recommendations r ON r.source_type=n.kind AND r.source_id=n.id
                                    UNION SELECT r.user_id,r.source_type,r.source_id,r.target_type,r.target_id FROM named n JOIN recommendations r ON r.target_type=n.kind AND r.target_id=n.id
                                )
                                SELECT family_name,'user'::text,r.user_id::text FROM naming r WHERE r.user_id IS NOT NULL
                                UNION SELECT family_name,'user',reader.scope_id FROM naming r CROSS JOIN LATERAL query_live_recommendation_readers(r.source_type,r.source_id,r.target_type,r.target_id) reader WHERE r.user_id IS NULL;
                        END IF;
                        IF source_table='recommendations' AND row_data->>'user_id' IS NULL THEN
                            RETURN QUERY SELECT family_name,'user'::text,reader.scope_id FROM query_live_recommendation_readers(row_data->>'source_type',row_data->>'source_id',row_data->>'target_type',row_data->>'target_id') reader;
                        ELSIF source_table IN ('recommendation_jobs','system_settings') AND row_data->>'user_id' IS NULL THEN
                            RETURN QUERY SELECT family_name,'user'::text,u.id::text FROM users u
                                WHERE u.roles ?| ARRAY['ROLE_ADMIN', 'ROLE_SUPER_ADMIN'] OR EXISTS(SELECT 1 FROM user_library_access a WHERE a.user_id=u.id) OR EXISTS(SELECT 1 FROM recommendations r WHERE r.user_id=u.id);
                        END IF;
                    END IF;
                END LOOP;
            END;
            $_$
            SQL);
    }

    public function down(Schema $schema): void
    {
        // Nothing to restore: the function finds the same audiences as the one it replaced.
    }
}
