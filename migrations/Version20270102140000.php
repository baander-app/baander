<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270102140000 extends AbstractMigration
{
    private const string COLUMNS = 'user_id,book_id,numbering,section,char_index,characters_before,read_at';

    public function getDescription(): string
    {
        return 'Keep how much of a book was in sight from the place where a member stopped';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE book_positions
                ADD characters_in_sight integer DEFAULT NULL,
                ADD CONSTRAINT chk_book_positions_characters_in_sight CHECK (
                    characters_in_sight IS NULL OR (characters_in_sight >= 0 AND section IS NOT NULL)
                )
            SQL);
        $this->capture(self::COLUMNS . ',characters_in_sight');
    }

    public function down(Schema $schema): void
    {
        $this->capture(self::COLUMNS);
        $this->addSql('ALTER TABLE book_positions DROP characters_in_sight');
    }

    /** The triggers that tell the member's open pages, which name the columns that they compare. */
    private function capture(string $columns): void
    {
        $capture = "EXECUTE FUNCTION query_live_capture_users_statement('{{$columns}}', '{activity}', '{user}')";
        foreach ([
            'insert' => 'REFERENCING NEW TABLE AS query_new_rows FOR EACH STATEMENT',
            'update' => 'REFERENCING OLD TABLE AS query_old_rows NEW TABLE AS query_new_rows FOR EACH STATEMENT',
            'delete' => 'REFERENCING OLD TABLE AS query_old_rows FOR EACH STATEMENT WHEN (pg_trigger_depth() = 0)',
        ] as $event => $rows) {
            $this->addSql("DROP TRIGGER query_capture_{$event} ON book_positions");
            $this->addSql("CREATE TRIGGER query_capture_{$event} AFTER {$event} ON book_positions {$rows} {$capture}");
        }
    }
}
