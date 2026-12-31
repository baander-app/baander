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
     * @param array{string, string} $from
     * @param array{string, string} $to
     */
    private function foldAgain(array $from, array $to): void
    {
        $keys = [];
        $publications = $this->connection->fetchAllAssociative(<<<'SQL'
            SELECT publication.id, publication.title, publication.title_key, (
                SELECT string_agg(concat_ws(' ', copy.stated ->> 'series', copy.relative_path), ' ' ORDER BY copy.created_at, copy.id)
                FROM publication_issues issue
                JOIN issue_copies copy ON copy.issue_id = issue.id
                WHERE issue.publication_id = publication.id
            ) AS names
            FROM publications publication
            SQL);
        foreach ($publications as ['id' => $id, 'title' => $title, 'title_key' => $key, 'names' => $names]) {
            // The key of a title that an administrator corrected still comes from the names of its files.
            $folded = $key === self::fold($title, $from) ? self::fold($title, $to) : self::foldWords($key, (string) $names, $from, $to);
            if ($folded !== $key) {
                $keys[$id] = $folded;
            }
        }
        $this->addSql(
            'UPDATE publications stored SET title_key = folded.key FROM jsonb_each_text(CAST(? AS jsonb)) AS folded (id, key) WHERE stored.id = CAST(folded.id AS uuid)',
            [json_encode((object) $keys, JSON_THROW_ON_ERROR)],
        );
    }

    /**
     * Folds each word of a key again that one of the names has.
     *
     * @param array{string, string} $from
     * @param array{string, string} $to
     */
    private static function foldWords(string $key, string $names, array $from, array $to): string
    {
        // Two spaces between words, because a replacement takes those on both of its sides.
        $spaced = static fn (string $words): string => ' ' . str_replace(' ', '  ', $words) . ' ';
        $folds = [];
        foreach (preg_split('/[^\p{L}\p{M}\p{N}]+/u', $names, flags: PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            $folds[$spaced(self::fold($word, $from))] ??= $spaced(self::fold($word, $to));
        }

        return (string) preg_replace('/ +/', ' ', strtr($spaced($key), $folds)) |> trim(...);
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
