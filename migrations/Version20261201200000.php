<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261201200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Bind each title of a disc backup to the Video that plays it.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("SET LOCAL lock_timeout = '5s'");
        $this->addSql(<<<'SQL'
            CREATE TABLE video_disc_titles (
                video_id UUID NOT NULL,
                disc_backup_id UUID NOT NULL,
                title_key TEXT NOT NULL,
                source_revision TEXT NOT NULL,
                PRIMARY KEY (video_id),
                CONSTRAINT chk_video_disc_titles_title_key CHECK (title_key ~ '^(dvd:title:[1-9][0-9]{0,4}|bluray:playlist:[0-9]{5})$'),
                CONSTRAINT chk_video_disc_titles_source_revision CHECK (source_revision ~ '^[0-9a-f]{64}$')
            )
            SQL);
        $this->addSql('CREATE UNIQUE INDEX uniq_video_disc_titles_disc_backup_id_title_key ON video_disc_titles (disc_backup_id, title_key)');
        $this->addSql('ALTER TABLE video_disc_titles ADD CONSTRAINT fk_video_disc_titles_video_id FOREIGN KEY (video_id) REFERENCES videos (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE video_disc_titles ADD CONSTRAINT fk_video_disc_titles_disc_backup_id FOREIGN KEY (disc_backup_id) REFERENCES library_disc_backups (id) ON DELETE CASCADE NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE video_disc_titles');
    }
}
