<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261219180000 extends AbstractMigration
{
    private const string COLUMNS = '{id,user_id,client_id,scopes,device_name,expires_at,interval,approved,denied,consumed_at,created_at}';
    private const string PREVIOUS_COLUMNS = '{id,user_id,client_id,scopes,expires_at,interval,approved,denied,consumed_at,created_at}';

    public function getDescription(): string
    {
        return 'Include the device name in device-code live capture so signed-in devices refresh when their label changes.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("SET LOCAL lock_timeout = '2s'");
        $this->replaceTriggers(self::COLUMNS);
    }

    public function down(Schema $schema): void
    {
        $this->addSql("SET LOCAL lock_timeout = '2s'");
        $this->replaceTriggers(self::PREVIOUS_COLUMNS);
    }

    private function replaceTriggers(string $columns): void
    {
        $this->addSql("CREATE OR REPLACE TRIGGER query_capture_insert AFTER INSERT ON oauth_device_codes REFERENCING NEW TABLE AS query_new_rows FOR EACH STATEMENT EXECUTE FUNCTION query_live_capture_users_statement('{$columns}', '{account,devices}', '{user}')");
        $this->addSql("CREATE OR REPLACE TRIGGER query_capture_update AFTER UPDATE ON oauth_device_codes REFERENCING OLD TABLE AS query_old_rows NEW TABLE AS query_new_rows FOR EACH STATEMENT EXECUTE FUNCTION query_live_capture_users_statement('{$columns}', '{account,devices}', '{user}')");
        $this->addSql("CREATE OR REPLACE TRIGGER query_capture_delete AFTER DELETE ON oauth_device_codes REFERENCING OLD TABLE AS query_old_rows FOR EACH STATEMENT EXECUTE FUNCTION query_live_capture_users_statement('{$columns}', '{account,devices}', '{user}')");
    }
}
