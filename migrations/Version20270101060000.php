<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Normalizer;

final class Version20270101060000 extends AbstractMigration
{
    /** What nobody sees: soft hyphens, joiners, marks for the direction of writing and their like. */
    private const string INVISIBLE = '[\u00AD\u0600-\u0605\u061C\u06DD\u070F\u180E\u200B-\u200F\u202A-\u202E\u2060-\u2064\u2066-\u206F\uFEFF\uE000-\uF8FF]+';

    /** Thai, Lao, Burmese and Khmer, which have no spaces between words. */
    private const string DIVIDED = '([\u0E01-\u0E3A\u0E40-\u0E5B\u0E81-\u0EDF\u1000-\u109F\uA9E0-\uA9FE\uAA60-\uAA7F\u1780-\u17F9\u19E0-\u19FF])';

    public function getDescription(): string
    {
        return 'Search the pages of issues without their accents, and a Thai word anywhere';
    }

    public function up(Schema $schema): void
    {
        $accents = self::accents();
        $this->addSql('ALTER TABLE issue_page_texts ADD COLUMN searched text DEFAULT NULL');
        $this->addSql(
            <<<'SQL'
                UPDATE issue_page_texts SET searched = btrim(regexp_replace(
                    translate(regexp_replace(normalize(text, NFKC), :invisible, '', 'g'), :accented, :letters), :divided, ' \1 ', 'g'
                ))
                SQL,
            ['invisible' => self::INVISIBLE, 'accented' => implode('', array_keys($accents)), 'letters' => implode('', $accents), 'divided' => self::DIVIDED],
        );
        $this->addSql('ALTER TABLE issue_page_texts ALTER COLUMN searched SET NOT NULL');
        $this->addSql('DROP INDEX idx_issue_page_texts_text_pgroonga_ngram');
        $this->indexWordsOf('searched');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX idx_issue_page_texts_searched_pgroonga_ngram');
        $this->indexWordsOf('text');
        $this->addSql('ALTER TABLE issue_page_texts DROP COLUMN searched');
    }

    private function indexWordsOf(string $column): void
    {
        $this->addSql("CREATE INDEX idx_issue_page_texts_{$column}_pgroonga_ngram ON issue_page_texts USING pgroonga ({$column}) WITH (tokenizer='TokenNgram', normalizers='NormalizerNFKC150')");
    }

    /** @return array<string, string> the letter alone by each Latin, Greek or Cyrillic one with accents; those of `å`, `ä`, `ö` and `ü` stay */
    private static function accents(): array
    {
        $letters = [];
        foreach ([...range(0xC0, 0x24F), ...range(0x370, 0x52F), ...range(0x1E00, 0x1FFF)] as $code) {
            $letter = mb_chr($code);
            if (preg_match('/^(\P{M})([\x{300}-\x{36F}])[\x{300}-\x{36F}]*$/u', (string) Normalizer::normalize($letter, Normalizer::FORM_D), $parts) === 1) {
                $own = (string) Normalizer::normalize($parts[1] . $parts[2]);
                $letters[$letter] = str_contains('åäöüÅÄÖÜ', $own) ? $own : $parts[1];
            }
        }

        return $letters;
    }
}
