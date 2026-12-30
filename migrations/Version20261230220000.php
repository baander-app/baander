<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261230220000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the page of all bookmarks to the sidebars that members saved for Reading';
    }

    /**
     * Below "All Titles". Where a member removed that, at the end of the library's section or of the
     * first one. An empty list stands for the default sidebar, which has the entry.
     */
    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            UPDATE user_sidebar_configs config
            SET sections = jsonb_insert(
                config.sections,
                place.path,
                '{"id": "ebooks-bookmarks", "type": "page_link", "label": "Bookmarks", "icon": "bookmark", "config": {"route": "/reading/bookmarks"}}',
                true
            )
            FROM user_sidebar_configs saved
            CROSS JOIN LATERAL (
                SELECT ARRAY[CAST(section.number - 1 AS text), 'items', CAST(COALESCE(entry.number - 1, -1) AS text)] AS path
                FROM jsonb_array_elements(saved.sections) WITH ORDINALITY AS section (content, number)
                LEFT JOIN LATERAL jsonb_array_elements(section.content->'items') WITH ORDINALITY AS entry (item, number)
                    ON entry.item->>'id' = 'ebooks-publications'
                ORDER BY entry.number IS NULL, section.content->>'id' IS DISTINCT FROM 'ebooks-library', section.number, entry.number
                LIMIT 1
            ) place
            WHERE saved.id = config.id AND config.media_type = 'ebooks'
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            UPDATE user_sidebar_configs
            SET sections = (
                SELECT jsonb_agg(jsonb_set(section.content, '{items}', (
                    SELECT COALESCE(jsonb_agg(entry.item ORDER BY entry.number), '[]')
                    FROM jsonb_array_elements(section.content->'items') WITH ORDINALITY AS entry (item, number)
                    WHERE entry.item->>'id' IS DISTINCT FROM 'ebooks-bookmarks'
                )) ORDER BY section.number)
                FROM jsonb_array_elements(user_sidebar_configs.sections) WITH ORDINALITY AS section (content, number)
            )
            WHERE media_type = 'ebooks' AND jsonb_path_exists(sections, '$[*].items[*] ? (@.id == "ebooks-bookmarks")')
            SQL);
    }
}
