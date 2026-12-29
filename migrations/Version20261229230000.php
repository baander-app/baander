<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261229230000 extends AbstractMigration
{
    /** The columns with a full-text index of the project's standard kind, by table. */
    private const array NAMES = ['albums' => 'title', 'artists' => 'name', 'genres' => 'name', 'movies' => 'title', 'songs' => 'title'];

    public function getDescription(): string
    {
        return 'Find names with a capital Æ, Ø, Ł, Þ or Œ in the catalog search';
    }

    public function up(Schema $schema): void
    {
        // NormalizerAuto leaves these capitals as they are and makes the search words lower case.
        $this->rebuildWith("normalizers='NormalizerNFKC150'");
    }

    public function down(Schema $schema): void
    {
        $this->rebuildWith("normalizer='NormalizerAuto'");
    }

    private function rebuildWith(string $normalizer): void
    {
        foreach (self::NAMES as $table => $column) {
            $index = "idx_{$table}_{$column}_pgroonga";
            $this->addSql("DROP INDEX {$index}");
            $this->addSql(<<<SQL
                CREATE INDEX {$index} ON {$table}
                    USING pgroonga ({$column}) WITH (
                        plugins='token_filters/stem', tokenizer='TokenNgram', {$normalizer},
                        token_filters='TokenFilterStem')
                SQL);
        }
    }
}
