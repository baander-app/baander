<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20270102000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep every request that waits for a page of a batch, where the batch had one page and one time';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE page_picture_batches
                ADD COLUMN waiting jsonb DEFAULT NULL,
                ADD CONSTRAINT chk_page_picture_batches_waiting CHECK (jsonb_typeof(waiting) = 'array')
            SQL);
        $this->addSql(<<<'SQL'
            UPDATE page_picture_batches
            SET waiting = jsonb_build_array(jsonb_build_object(
                'token', 'before', 'page', COALESCE(requested_page, first_page), 'at', extract(epoch FROM requested_at)))
            WHERE requested_at IS NOT NULL
            SQL);
        $this->addSql('ALTER TABLE page_picture_batches DROP COLUMN requested_page, DROP COLUMN requested_at');
    }

    public function down(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE page_picture_batches
                ADD COLUMN requested_page integer DEFAULT NULL,
                ADD COLUMN requested_at timestamptz DEFAULT NULL
            SQL);
        // The entry with the latest mark stands last.
        $this->addSql(<<<'SQL'
            UPDATE page_picture_batches
            SET requested_page = (waiting -> -1 ->> 'page')::integer, requested_at = to_timestamp((waiting -> -1 ->> 'at')::double precision)
            WHERE waiting IS NOT NULL
            SQL);
        $this->addSql('ALTER TABLE page_picture_batches DROP COLUMN waiting');
    }
}
