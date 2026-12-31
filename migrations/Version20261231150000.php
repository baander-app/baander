<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261231150000 extends AbstractMigration
{
    /** The captured columns of each table before and after this migration. */
    private const array CAPTURED = [
        'publications' => [
            'id,public_id,library_id,title_key,title,title_locked,created_at',
            ',right_to_left,direction_locked',
        ],
        'publication_issues' => [
            'id,public_id,library_id,publication_id,issue_date,date_precision,week,number,year,sort_date,sort_number,designation_locked,publication_locked,created_at',
            ',kind,name',
        ],
        'issue_copies' => [
            'id,public_id,issue_id,library_id,path,relative_path,hash,size,name_read,condition,page_count,page_sizes,has_text,fully_read,cover_fingerprint,cover_image_id,created_at,has_recognized_text',
            ',stated',
        ],
    ];

    public function getDescription(): string
    {
        return 'Tell comics from magazines, and keep the names of their stories, their direction and what their files say of themselves';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE publications ADD COLUMN right_to_left boolean DEFAULT FALSE NOT NULL, ADD COLUMN direction_locked boolean DEFAULT FALSE NOT NULL');
        $this->addSql("ALTER TABLE publication_issues ADD COLUMN kind text DEFAULT 'magazine' NOT NULL, ADD COLUMN name text DEFAULT NULL");
        $this->addSql("ALTER TABLE publication_issues ADD CONSTRAINT chk_publication_issues_kind CHECK (kind IN ('magazine', 'comic'))");
        $this->addSql("ALTER TABLE publication_issues ADD CONSTRAINT chk_publication_issues_name_not_blank CHECK (name ~ '\\S')");
        $this->addSql('ALTER TABLE issue_copies ADD COLUMN stated jsonb DEFAULT NULL');
        $this->addSql("ALTER TABLE issue_copies ADD CONSTRAINT chk_issue_copies_stated_object CHECK (jsonb_typeof(stated) = 'object')");
        foreach (self::CAPTURED as $table => [$former, $added]) {
            $this->capture($table, $former . $added);
        }
    }

    public function down(Schema $schema): void
    {
        foreach (self::CAPTURED as $table => [$former]) {
            $this->capture($table, $former);
        }
        $this->addSql('ALTER TABLE issue_copies DROP COLUMN stated');
        $this->addSql('ALTER TABLE publication_issues DROP COLUMN name, DROP COLUMN kind');
        $this->addSql('ALTER TABLE publications DROP COLUMN direction_locked, DROP COLUMN right_to_left');
    }

    private function capture(string $table, string $columns): void
    {
        $capture = "EXECUTE FUNCTION query_live_capture_row('{{$columns}}', '{catalog}', '{library}')";
        foreach ([
            'insert' => "AFTER INSERT ON {$table} FOR EACH ROW",
            'update' => "BEFORE UPDATE ON {$table} FOR EACH ROW",
            'delete' => "BEFORE DELETE ON {$table} FOR EACH ROW WHEN (pg_trigger_depth() = 0)",
        ] as $event => $when) {
            $this->addSql("DROP TRIGGER query_capture_{$event} ON {$table}");
            $this->addSql("CREATE TRIGGER query_capture_{$event} {$when} {$capture}");
        }
    }
}
