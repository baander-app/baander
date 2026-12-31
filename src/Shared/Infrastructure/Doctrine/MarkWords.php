<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Doctrine;

/** Finds marks by the words that a member wrote or marked. */
final readonly class MarkWords
{
    /** Words in quotation marks belong together; a mark that is not closed counts as none. */
    private const string TERMS = '/["“”„‟«»](?<quoted>[^"“”„‟«»]*[^\s"“”„‟«»][^"“”„‟«»]*)["“”„‟«»]|(?<word>[^\s"“”„‟«»]+)/u';

    /**
     * That the note and the passage together hold all words of a query, in any order and case.
     *
     * @return array{string, list<string>} a condition, and the patterns for its parameter `words`, an array of strings
     */
    public static function condition(string $query, string $noteColumn, string $textColumn): array
    {
        preg_match_all(self::TERMS, mb_scrub($query), $terms, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        $words = array_map(static fn (array $term): string => mb_trim($term['quoted'] ?? $term['word']), $terms);

        return [
            $words === [] ? 'TRUE' : "concat_ws(E'\\n', {$noteColumn}, {$textColumn}) ILIKE ALL (ARRAY[:words])",
            array_map(static fn (string $word): string => '%' . addcslashes($word, '%_\\') . '%', $words),
        ];
    }
}
