<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261202150000 extends AbstractMigration
{
    private const string BACKUP_COLUMNS = '{id,library_id,relative_path,candidate_kind,observed_present,probe_metadata}';
    private const string TITLE_COLUMNS = '{video_id,disc_backup_id,title_key,source_revision}';

    public function getDescription(): string
    {
        return 'Capture disc backup observations and disc title bindings for the members of the backup library.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("SET LOCAL lock_timeout = '5s'");
        $this->addSql(self::libraryRoutes(discBackups: true));
        $this->addCapture('library_disc_backups', self::BACKUP_COLUMNS, '{library}');
        $this->addCapture('video_disc_titles', self::TITLE_COLUMNS, '{disc-backup}');
    }

    public function down(Schema $schema): void
    {
        $this->addSql("SET LOCAL lock_timeout = '5s'");
        foreach (['video_disc_titles', 'library_disc_backups'] as $table) {
            $this->addSql("DROP TRIGGER query_capture_before ON {$table}");
            $this->addSql("DROP TRIGGER query_capture_insert ON {$table}");
        }
        $this->addSql(self::libraryRoutes(discBackups: false));
    }

    private function addCapture(string $table, string $columns, string $routes): void
    {
        $this->addSql("CREATE TRIGGER query_capture_before BEFORE UPDATE OR DELETE ON {$table} FOR EACH ROW EXECUTE FUNCTION query_live_capture_row('{$columns}', '{catalog}', '{$routes}')");
        $this->addSql("CREATE TRIGGER query_capture_insert AFTER INSERT ON {$table} FOR EACH ROW EXECUTE FUNCTION query_live_capture_row('{$columns}', '{catalog}', '{$routes}')");
    }

    /**
     * The route function as Version20261030210000 created it. A binding names its backup but not
     * the library, so the disc-backup route reads the backup row; when the backup itself is
     * deleted that row is gone, and the backup's own capture reports the library instead.
     */
    private static function libraryRoutes(bool $discBackups): string
    {
        $discBackupRoute = $discBackups
            ? "WHEN 'disc-backup' THEN RETURN QUERY SELECT b.library_id::text FROM library_disc_backups b WHERE b.id = nullif(row_data->>'disc_backup_id','')::uuid;"
            : '';

        return str_replace('-- disc-backup route', $discBackupRoute, <<<'SQL'
            CREATE OR REPLACE FUNCTION query_live_libraries(route text, row_data jsonb)
            RETURNS TABLE(scope_id text) LANGUAGE plpgsql STABLE AS $$
            BEGIN
                CASE route
                WHEN 'library' THEN RETURN QUERY SELECT row_data->>'library_id';
                WHEN 'library-self' THEN RETURN QUERY SELECT row_data->>'id';
                WHEN 'album' THEN RETURN QUERY SELECT a.library_id::text FROM albums a WHERE a.id = nullif(row_data->>'album_id','')::uuid;
                WHEN 'song' THEN RETURN QUERY SELECT a.library_id::text FROM songs s JOIN albums a ON a.id = s.album_id WHERE s.id = nullif(row_data->>'song_id','')::uuid;
                WHEN 'movie' THEN RETURN QUERY SELECT m.library_id::text FROM movies m WHERE m.id = nullif(row_data->>'movie_id','')::uuid;
                WHEN 'artist' THEN RETURN QUERY
                    SELECT a.library_id::text FROM artist_album aa JOIN albums a ON a.id=aa.album_id WHERE aa.artist_id = nullif(row_data->>'id','')::uuid
                    UNION SELECT a.library_id::text FROM artist_song ar JOIN songs s ON s.id=ar.song_id JOIN albums a ON a.id=s.album_id WHERE ar.artist_id = nullif(row_data->>'id','')::uuid;
                WHEN 'genre' THEN RETURN QUERY
                    SELECT a.library_id::text FROM genre_album ga JOIN albums a ON a.id=ga.album_id WHERE ga.genre_id = nullif(row_data->>'id','')::uuid
                    UNION SELECT a.library_id::text FROM genre_song gs JOIN songs s ON s.id=gs.song_id JOIN albums a ON a.id=s.album_id WHERE gs.genre_id = nullif(row_data->>'id','')::uuid
                    UNION SELECT m.library_id::text FROM genre_movie gm JOIN movies m ON m.id=gm.movie_id WHERE gm.genre_id = nullif(row_data->>'id','')::uuid;
                WHEN 'collection' THEN RETURN QUERY SELECT m.library_id::text FROM movies m WHERE m.tmdb_collection_id=nullif(row_data->>'tmdb_collection_id','')::integer;
                WHEN 'video' THEN RETURN QUERY SELECT m.library_id::text FROM movie_video mv JOIN movies m ON m.id=mv.movie_id WHERE mv.video_id = nullif(row_data->>'id','')::uuid;
                WHEN 'image' THEN RETURN QUERY
                    SELECT a.library_id::text FROM albums a WHERE a.id = nullif(row_data->>'album_id','')::uuid OR a.cover_image_id = nullif(row_data->>'id','')::uuid
                    UNION SELECT q.scope_id FROM query_live_libraries('artist',jsonb_build_object('id',row_data->>'artist_id')) q
                    UNION SELECT q.scope_id FROM artists ar CROSS JOIN LATERAL query_live_libraries('artist',jsonb_build_object('id',ar.id)) q WHERE ar.cover_image_id = nullif(row_data->>'id','')::uuid;
                -- disc-backup route
                ELSE NULL;
                END CASE;
            END;
            $$
            SQL);
    }
}
