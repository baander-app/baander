<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270101050000 extends AbstractMigration
{
    private const array COLUMNS = [
        'page_marks' => 'id,public_id,user_id,issue_id,page,note,text,color,lines,created_at,updated_at',
        'book_marks' => 'id,public_id,user_id,book_id,numbering,section,char_index,note,text,color,created_at,updated_at',
    ];

    public function getDescription(): string
    {
        return 'Announce bookmarks and highlights apart from the places that a member reads at';
    }

    public function up(Schema $schema): void
    {
        $this->captureAs('marks');
    }

    public function down(Schema $schema): void
    {
        $this->captureAs('activity');
    }

    private function captureAs(string $family): void
    {
        foreach (self::COLUMNS as $table => $columns) {
            $capture = "EXECUTE FUNCTION query_live_capture_users_statement('{{$columns}}', '{{$family}}', '{user}')";
            foreach ([
                'insert' => 'REFERENCING NEW TABLE AS query_new_rows FOR EACH STATEMENT',
                'update' => 'REFERENCING OLD TABLE AS query_old_rows NEW TABLE AS query_new_rows FOR EACH STATEMENT',
                'delete' => 'REFERENCING OLD TABLE AS query_old_rows FOR EACH STATEMENT WHEN (pg_trigger_depth() = 0)',
            ] as $event => $rows) {
                $this->addSql("CREATE OR REPLACE TRIGGER query_capture_{$event} AFTER {$event} ON {$table} {$rows} {$capture}");
            }
        }
    }
}
