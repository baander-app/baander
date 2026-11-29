<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261129120200 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Capture member series subtitle changes for the owning preference audience.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("SET LOCAL lock_timeout = '5s'");
        $columns = '{user_id,series_id,mode,language,forced,sdh,title,version,created_at}';
        foreach (['insert' => 'NEW TABLE AS query_new_rows', 'update' => 'OLD TABLE AS query_old_rows NEW TABLE AS query_new_rows', 'delete' => 'OLD TABLE AS query_old_rows'] as $operation => $transition) {
            $event = strtoupper($operation);
            $this->addSql("CREATE TRIGGER query_capture_{$operation} AFTER {$event} ON member_series_subtitle_preferences REFERENCING {$transition} FOR EACH STATEMENT EXECUTE FUNCTION query_live_capture_users_statement('{$columns}', '{preferences}', '{user}')");
        }
    }

    public function down(Schema $schema): void
    {
        foreach (['insert', 'update', 'delete'] as $operation) {
            $this->addSql("DROP TRIGGER query_capture_{$operation} ON member_series_subtitle_preferences");
        }
    }
}
