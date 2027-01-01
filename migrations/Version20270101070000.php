<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270101070000 extends AbstractMigration
{
    private const string COLUMNS = 'id,public_id,name,slug,path,type,filesystem_type,sort_order,last_scan,created_at,scan_status';

    private const string FAMILIES = 'libraries,catalog,activity,playlists,recommendations,admin-metadata';

    public function getDescription(): string
    {
        return 'Say of a library of podcasts that the server keeps its files itself';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE libraries ADD COLUMN kept boolean DEFAULT FALSE NOT NULL');
        $this->addSql("ALTER TABLE libraries ADD CONSTRAINT chk_libraries_kept_type CHECK ((NOT kept) OR type = 'podcast')");
        $this->captureLibraries(self::COLUMNS . ',kept');
    }

    public function down(Schema $schema): void
    {
        $this->captureLibraries(self::COLUMNS);
        $this->addSql('ALTER TABLE libraries DROP COLUMN kept');
    }

    private function captureLibraries(string $columns): void
    {
        foreach ([
            'insert' => ['AFTER INSERT', self::FAMILIES],
            'before' => ['BEFORE UPDATE', self::FAMILIES],
            'delete' => ['BEFORE DELETE', self::FAMILIES . ',admin-media'],
        ] as $name => [$event, $families]) {
            $this->addSql("CREATE OR REPLACE TRIGGER query_capture_{$name} {$event} ON libraries FOR EACH ROW EXECUTE FUNCTION query_live_capture_row('{{$columns}}', '{{$families}}', '{library-self,admin}')");
        }
    }
}
