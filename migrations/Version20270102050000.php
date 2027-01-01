<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Captures deleted titles and deleted rows of the file index once per audience and statement. Both go in parts when
 * their library does. For each row, the capture took more than half of the time of its deletion, and a row of the file
 * index wrote at least three entries into the inbox of the live updates, which the projector empties at 4,000 a
 * second: a library with 200,000 files would keep every other change from its readers for two minutes.
 */
final class Version20270102050000 extends AbstractMigration
{
    private const string FILE_INDEX = "'{id,library_id,path,hash,size,extension,modified_at,available}', '{catalog,libraries,activity,admin-media,playlists,recommendations}', '{library}'";

    /** The titles that tell the readers of their library alone, whose ID they hold, with the columns of their capture. */
    private const array TITLES = [
        'publications' => 'id,public_id,library_id,title_key,title,title_locked,created_at,right_to_left,direction_locked',
        'publication_issues' => 'id,public_id,library_id,publication_id,issue_date,date_precision,week,number,year,sort_date,sort_number,designation_locked,publication_locked,created_at,kind,name',
        'audiobooks' => 'id,public_id,library_id,title,subtitle,authors,narrators,series,series_place,published_year,publisher,description,asin,isbn,locked_fields,length_ms,cover_image_id,created_at',
        'podcast_shows' => 'id,public_id,library_id,folder,title,author,description,feed_url,locked_fields,cover_image_id,created_at',
        'podcast_episodes' => 'id,public_id,show_id,library_id,path,relative_path,hash,size,condition,length_ms,codec,stream_index,channels,title,published_at,published_on,date_source,season,number,description,guid,locked_fields,cover_image_id,created_at',
        'books' => 'id,public_id,library_id,title,authors,series,series_number,published_year,publisher,language,description,locked_fields,created_at',
    ];

    public function getDescription(): string
    {
        return 'Record the audiences of deleted titles and files once per statement';
    }

    public function up(Schema $schema): void
    {
        foreach (self::TITLES as $table => $columns) {
            $this->addSql("DROP TRIGGER query_capture_delete ON {$table}");
            $this->captureDeletions($table, "query_live_capture_statement('{{$columns}}', '{catalog}', '{library}', '{library_id}')");
        }

        // Besides the readers of its library, a file reaches those who have its song, so a path without one tells nobody more.
        $this->addSql(<<<'SQL'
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
            SQL);
        $this->addSql('DROP TRIGGER query_capture_before ON library_file_index');
        $this->addSql('CREATE TRIGGER query_capture_before BEFORE UPDATE ON library_file_index FOR EACH ROW WHEN (pg_trigger_depth() = 0) EXECUTE FUNCTION query_live_capture_row(' . self::FILE_INDEX . ')');
        $this->captureDeletions('library_file_index', 'query_live_capture_deleted_files(' . self::FILE_INDEX . ')');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TRIGGER query_capture_delete ON library_file_index');
        $this->addSql('DROP TRIGGER query_capture_before ON library_file_index');
        $this->addSql('CREATE TRIGGER query_capture_before BEFORE DELETE OR UPDATE ON library_file_index FOR EACH ROW WHEN (pg_trigger_depth() = 0) EXECUTE FUNCTION query_live_capture_row(' . self::FILE_INDEX . ')');
        $this->addSql('DROP FUNCTION query_live_capture_deleted_files()');
        foreach (self::TITLES as $table => $columns) {
            $this->addSql("DROP TRIGGER query_capture_delete ON {$table}");
            $this->addSql("CREATE TRIGGER query_capture_delete BEFORE DELETE ON {$table} FOR EACH ROW WHEN (pg_trigger_depth() = 0) EXECUTE FUNCTION query_live_capture_row('{{$columns}}', '{catalog}', '{library}')");
        }
    }

    private function captureDeletions(string $table, string $function): void
    {
        $this->addSql("CREATE TRIGGER query_capture_delete AFTER DELETE ON {$table} REFERENCING OLD TABLE AS query_old_rows FOR EACH STATEMENT WHEN (pg_trigger_depth() = 0) EXECUTE FUNCTION {$function}");
    }
}
