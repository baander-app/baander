<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261219170000 extends AbstractMigration
{
    private const string COLUMNS = '{id,song_id,plain_lyrics,synced_lyrics,source,source_url,lrclib_id,is_instrumental,created_at}';

    public function getDescription(): string
    {
        return 'Stop lyrics row capture from advertising the catalog family while bulk fetches store lyrics.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("SET LOCAL lock_timeout = '2s'");
        $this->replaceTriggers('{lyrics,admin-metadata}');
    }

    public function down(Schema $schema): void
    {
        $this->addSql("SET LOCAL lock_timeout = '2s'");
        $this->replaceTriggers('{lyrics,catalog,admin-metadata}');
    }

    private function replaceTriggers(string $families): void
    {
        $this->addSql("CREATE OR REPLACE TRIGGER query_capture_before BEFORE UPDATE OR DELETE ON lyrics FOR EACH ROW EXECUTE FUNCTION query_live_capture_row('" . self::COLUMNS . "', '{$families}', '{song}')");
        $this->addSql("CREATE OR REPLACE TRIGGER query_capture_insert AFTER INSERT ON lyrics FOR EACH ROW EXECUTE FUNCTION query_live_capture_row('" . self::COLUMNS . "', '{$families}', '{song}')");
    }
}
