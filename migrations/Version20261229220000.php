<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261229220000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Index the words on the pages of issues';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE INDEX idx_issue_page_texts_text_pgroonga_ngram ON issue_page_texts
                USING pgroonga (text) WITH (tokenizer='TokenNgram', normalizers='NormalizerNFKC150')
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX idx_issue_page_texts_text_pgroonga_ngram');
    }
}
