<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Normalizer;

/** Has both folds in itself, because the application's can change after this has run. */
final class Version20261231203000 extends AbstractMigration
{
    private const array TRANSCRIPTIONS = ['æ' => 'ae', 'ø' => 'oe', 'å' => 'aa', 'ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss'];
    private const array EVERY_MARK = ["/\p{Mn}+|['’]/u", '/[^\p{L}\p{N}]+/u'];
    private const array EUROPEAN_ACCENTS = ['/[\x{0300}-\x{036F}\'’]+/u', '/[^\p{L}\p{M}\p{N}]+/u'];

    public function getDescription(): string
    {
        return 'Keep the vowel signs of other scripts in the keys by which publications are found and told apart';
    }

    public function up(Schema $schema): void
    {
        $this->foldAgain(self::EVERY_MARK, self::EUROPEAN_ACCENTS);
    }

    public function down(Schema $schema): void
    {
        $this->foldAgain(self::EUROPEAN_ACCENTS, self::EVERY_MARK);
    }

    /**
     * A key that does not come from the title belongs to a title that an administrator corrected, and stays.
     *
     * @param array{string, string} $from
     * @param array{string, string} $to
     */
    private function foldAgain(array $from, array $to): void
    {
        $keys = [];
        foreach ($this->connection->fetchAllAssociative('SELECT id, title, title_key FROM publications') as ['id' => $id, 'title' => $title, 'title_key' => $key]) {
            if ($key === self::fold($title, $from) && $key !== self::fold($title, $to)) {
                $keys[$id] = self::fold($title, $to);
            }
        }
        $this->addSql(
            'UPDATE publications stored SET title_key = folded.key FROM jsonb_each_text(CAST(? AS jsonb)) AS folded (id, key) WHERE stored.id = CAST(folded.id AS uuid)',
            [json_encode((object) $keys, JSON_THROW_ON_ERROR)],
        );
    }

    /** @param array{string, string} $patterns what is dropped, and what separates words */
    private static function fold(string $title, array $patterns): string
    {
        $lowercase = (string) Normalizer::normalize($title) |> mb_strtolower(...);
        $decomposed = Normalizer::normalize(strtr($lowercase, self::TRANSCRIPTIONS), Normalizer::FORM_D);
        $words = preg_replace($patterns, ['', ' '], (string) $decomposed) |> strval(...) |> trim(...);

        return $words !== '' ? $words : trim($lowercase);
    }
}
