<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261227133000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store a sidebar as its sections instead of a flat list of items';
    }

    public function up(Schema $schema): void
    {
        $this->releaseCaptures();
        $this->addSql('ALTER TABLE user_sidebar_configs RENAME COLUMN items TO sections');
        $this->addSql('ALTER TABLE user_sidebar_configs RENAME CONSTRAINT chk_user_sidebar_configs_items_size TO chk_user_sidebar_configs_sections_size');
        // The section of an item was read off its ID. An empty list stands for the default sidebar.
        $this->addSql(<<<'SQL'
            WITH entries AS (
                SELECT config.id, config.media_type, entry.item, entry.place,
                    CASE
                        WHEN entry.item->>'id' ~ '-(home|browse)$' THEN 'quick-jump'
                        WHEN entry.item->>'id' ~ '^movies-people$|-(items|albums|artists|songs|genres|directors|shows|networks|episodes|venues|authors|series|books)$' THEN 'library'
                        WHEN entry.item->>'id' ~ '^movies-collections-page$|-(playlists|favorites|watchlists|subscriptions|shelves|reading-lists)$' THEN 'collections'
                        ELSE 'discover'
                    END AS section
                FROM user_sidebar_configs AS config
                CROSS JOIN LATERAL jsonb_array_elements(config.sections) WITH ORDINALITY AS entry (item, place)
            ), grouped AS (
                SELECT id, media_type, min(place) AS place, jsonb_build_object(
                    'id', media_type || '-' || section,
                    'label', initcap(replace(section, '-', ' ')),
                    'type', 'navigation',
                    'items', jsonb_agg(item ORDER BY place)
                ) AS section
                FROM entries
                GROUP BY id, media_type, section
            ), converted AS (
                SELECT id, jsonb_agg(section ORDER BY place) || jsonb_build_array(jsonb_build_object(
                    'id', media_type || '-yours',
                    'label', 'Yours',
                    'type', 'navigation',
                    'items', jsonb_build_array(
                        jsonb_build_object('id', media_type || '-parties', 'type', 'page_link', 'label', 'Party rooms', 'icon', 'users', 'config', jsonb_build_object('route', '/party/rooms')),
                        jsonb_build_object('id', media_type || '-downloads', 'type', 'page_link', 'label', 'Downloads', 'icon', 'download', 'config', jsonb_build_object('route', '/downloads'))
                    )
                )) AS sections
                FROM grouped
                GROUP BY id, media_type
            )
            UPDATE user_sidebar_configs
            SET sections = converted.sections
            FROM converted
            WHERE converted.id = user_sidebar_configs.id
            SQL);
        $this->captureChangesOf('sections');
    }

    public function down(Schema $schema): void
    {
        $this->releaseCaptures();
        $this->addSql(<<<'SQL'
            UPDATE user_sidebar_configs
            SET sections = COALESCE((
                SELECT jsonb_agg(entry.item ORDER BY section.place, entry.place)
                FROM jsonb_array_elements(user_sidebar_configs.sections) WITH ORDINALITY AS section (content, place)
                CROSS JOIN LATERAL jsonb_array_elements(section.content->'items') WITH ORDINALITY AS entry (item, place)
                WHERE COALESCE(entry.item->>'id', '') NOT IN (user_sidebar_configs.media_type || '-parties', user_sidebar_configs.media_type || '-downloads')
            ), '[]')
            SQL);
        $this->addSql('ALTER TABLE user_sidebar_configs RENAME CONSTRAINT chk_user_sidebar_configs_sections_size TO chk_user_sidebar_configs_items_size');
        $this->addSql('ALTER TABLE user_sidebar_configs RENAME COLUMN sections TO items');
        $this->captureChangesOf('items');
    }

    /** A rename leaves the column names in the arguments of the capture triggers as they were. */
    private function releaseCaptures(): void
    {
        foreach (['insert', 'update', 'delete'] as $event) {
            $this->addSql("DROP TRIGGER query_capture_{$event} ON user_sidebar_configs");
        }
    }

    private function captureChangesOf(string $column): void
    {
        foreach ([
            'insert' => 'NEW TABLE AS query_new_rows',
            'update' => 'OLD TABLE AS query_old_rows NEW TABLE AS query_new_rows',
            'delete' => 'OLD TABLE AS query_old_rows',
        ] as $event => $rows) {
            $this->addSql(sprintf(
                "CREATE TRIGGER query_capture_%s AFTER %s ON user_sidebar_configs REFERENCING %s FOR EACH STATEMENT EXECUTE FUNCTION query_live_capture_users_statement('{id,user_id,media_type,%s,created_at}', '{preferences}', '{user}')",
                $event,
                strtoupper($event),
                $rows,
                $column,
            ));
        }
    }
}
