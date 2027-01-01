<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270101120000 extends AbstractMigration
{
    #[\Override]
    public function getDescription(): string
    {
        return 'Keep whether a member wants to be told about new episodes of a show';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE podcast_show_choices ADD COLUMN notify boolean DEFAULT FALSE NOT NULL');
        $this->capture('user_id,show_id,oldest_first,speed,notify');
    }

    public function down(Schema $schema): void
    {
        $this->capture('user_id,show_id,oldest_first,speed');
        $this->addSql('ALTER TABLE podcast_show_choices DROP COLUMN notify');
    }

    private function capture(string $columns): void
    {
        $capture = "EXECUTE FUNCTION query_live_capture_users_statement('{{$columns}}', '{activity}', '{user}')";
        foreach ([
            'insert' => 'REFERENCING NEW TABLE AS query_new_rows FOR EACH STATEMENT',
            'update' => 'REFERENCING OLD TABLE AS query_old_rows NEW TABLE AS query_new_rows FOR EACH STATEMENT',
            'delete' => 'REFERENCING OLD TABLE AS query_old_rows FOR EACH STATEMENT WHEN (pg_trigger_depth() = 0)',
        ] as $event => $rows) {
            $this->addSql("CREATE OR REPLACE TRIGGER query_capture_{$event} AFTER {$event} ON podcast_show_choices {$rows} {$capture}");
        }
    }
}
