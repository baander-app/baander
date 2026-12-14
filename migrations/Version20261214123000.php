<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261214123000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Index the failed and closed disc menu sessions by creation, which the daily cache sweep deletes a day after they end.';
    }

    public function up(Schema $schema): void
    {
        // The build holds SHARE on disc_menu_sessions, so lease renewals wait while it runs; the
        // timeout fails the migration rather than queue it, and every renewal behind it, behind a
        // long transaction.
        $this->addSql("SET LOCAL lock_timeout = '2s'");
        $this->addSql("CREATE INDEX idx_disc_menu_sessions_created_at_id_final ON disc_menu_sessions (created_at, id) WHERE status IN ('failed', 'closed')");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("SET LOCAL lock_timeout = '2s'");
        $this->addSql('DROP INDEX idx_disc_menu_sessions_created_at_id_final');
    }
}
