<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Every entry of a playlist has the same audience, and a write can move thousands of them, so their
 * capture resolves each audience once per statement.
 */
final class Version20261225050000 extends AbstractMigration
{
    private const string CAPTURE = "'{id,playlist_id,song_id,position,created_at}', '{playlists}', '{playlist}'";

    public function getDescription(): string
    {
        return 'Capture playlist entry changes per statement';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE FUNCTION query_live_capture_statement() RETURNS trigger
                LANGUAGE plpgsql
                AS $_$
            DECLARE
                relevant text[] := TG_ARGV[0]::text[];
                audience_columns text[] := TG_ARGV[3]::text[];
                audiences jsonb[];
            BEGIN
                IF TG_OP='INSERT' THEN
                    SELECT array_agg(DISTINCT (SELECT jsonb_object_agg(k,to_jsonb(n)->k) FROM unnest(audience_columns) k))
                    INTO audiences FROM query_new_rows n;
                ELSIF TG_OP='DELETE' THEN
                    SELECT array_agg(DISTINCT (SELECT jsonb_object_agg(k,to_jsonb(o)->k) FROM unnest(audience_columns) k))
                    INTO audiences FROM query_old_rows o;
                ELSE
                    WITH old_values AS (
                        SELECT (SELECT jsonb_object_agg(k,to_jsonb(o)->k) FROM unnest(relevant) k) value FROM query_old_rows o
                    ), new_values AS (
                        SELECT (SELECT jsonb_object_agg(k,to_jsonb(n)->k) FROM unnest(relevant) k) value FROM query_new_rows n
                    ), changed AS (
                        (SELECT value FROM old_values EXCEPT SELECT value FROM new_values)
                        UNION ALL (SELECT value FROM new_values EXCEPT SELECT value FROM old_values)
                    )
                    SELECT array_agg(DISTINCT (SELECT jsonb_object_agg(k,c.value->k) FROM unnest(audience_columns) k))
                    INTO audiences FROM changed c;
                END IF;
                IF audiences IS NOT NULL THEN
                    INSERT INTO query_change_inbox(family,scope_kind,scope_id)
                    SELECT DISTINCT resolved.family,resolved.scope_kind,resolved.scope_id
                    FROM unnest(audiences) audience
                    CROSS JOIN LATERAL query_live_capture(TG_TABLE_NAME,audience,TG_ARGV[1]::text[],TG_ARGV[2]::text[]) resolved;
                END IF;
                RETURN NULL;
            END;
            $_$
            SQL);
        $this->addSql('DROP TRIGGER query_capture_before ON playlist_song');
        $this->addSql('DROP TRIGGER query_capture_insert ON playlist_song');
        foreach ([
            'insert' => 'NEW TABLE AS query_new_rows',
            'update' => 'OLD TABLE AS query_old_rows NEW TABLE AS query_new_rows',
            'delete' => 'OLD TABLE AS query_old_rows',
        ] as $event => $rows) {
            $this->addSql(sprintf(
                "CREATE TRIGGER query_capture_%s AFTER %s ON playlist_song REFERENCING %s FOR EACH STATEMENT EXECUTE FUNCTION query_live_capture_statement(%s, '{playlist_id}')",
                $event,
                strtoupper($event),
                $rows,
                self::CAPTURE,
            ));
        }
    }

    public function down(Schema $schema): void
    {
        foreach (['insert', 'update', 'delete'] as $event) {
            $this->addSql('DROP TRIGGER query_capture_' . $event . ' ON playlist_song');
        }
        $this->addSql('DROP FUNCTION query_live_capture_statement()');
        $this->addSql('CREATE TRIGGER query_capture_before BEFORE UPDATE OR DELETE ON playlist_song FOR EACH ROW EXECUTE FUNCTION query_live_capture_row(' . self::CAPTURE . ')');
        $this->addSql('CREATE TRIGGER query_capture_insert AFTER INSERT ON playlist_song FOR EACH ROW EXECUTE FUNCTION query_live_capture_row(' . self::CAPTURE . ')');
    }
}
