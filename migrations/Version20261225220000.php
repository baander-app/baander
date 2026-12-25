<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261225220000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Tell the generation a transcode request began from the one a worker claimed';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE transcode_runtime_state ADD COLUMN requested_generation integer DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE transcode_runtime_state DROP COLUMN requested_generation');
    }
}
