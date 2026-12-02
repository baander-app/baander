<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261202174500 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Record since when each disc menu session has waited for its member, so an idle menu closes and a start can end a silent one.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("SET LOCAL lock_timeout = '5s'");
        $this->addSql('ALTER TABLE disc_menu_sessions ADD idle_since TIMESTAMPTZ');
        // A stored session's last input is unknown. Its last change stands in: a worker renewing an open
        // session changes it every few seconds, so an open menu keeps the whole idle limit.
        $this->addSql('UPDATE disc_menu_sessions SET idle_since = updated_at');
        $this->addSql('ALTER TABLE disc_menu_sessions ALTER idle_since SET NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql("SET LOCAL lock_timeout = '5s'");
        $this->addSql('ALTER TABLE disc_menu_sessions DROP COLUMN idle_since');
    }
}
