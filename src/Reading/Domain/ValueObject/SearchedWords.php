<?php

declare(strict_types=1);

namespace App\Reading\Domain\ValueObject;

use Normalizer;

/**
 * What a member searches on the pages of issues: single words, and words in quotation marks, which are
 * found only as they stand there. A page has to hold every term.
 */
final readonly class SearchedWords
{
    private const string TERMS = '/["“”„‟«»](?<quoted>[^"“”„‟«»]*[\p{L}\p{N}][^"“”„‟«»]*)["“”„‟«»]|(?<word>[\p{L}\p{M}\p{N}]+)/u';

    /** @param list<SearchedTerm> $terms */
    private function __construct(public array $terms)
    {
    }

    /** A quotation mark that is not closed counts as none, so that the results stay while somebody types. */
    public static function in(string $query): self
    {
        $composed = Normalizer::normalize(mb_scrub($query), Normalizer::FORM_KC);
        preg_match_all(self::TERMS, mb_strtolower((string) $composed), $found, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        $terms = [];
        foreach ($found as ['quoted' => $quoted, 'word' => $word]) {
            $term = $quoted === null ? SearchedTerm::word((string) $word) : SearchedTerm::quoted(mb_trim($quoted));
            $terms[$term->pattern()] = $term;
        }

        return new self(array_values($terms));
    }

    public function isEmpty(): bool
    {
        return $this->terms === [];
    }

    /** @return list<string> for each term a caseless expression, without delimiters, for what it finds */
    public function patterns(): array
    {
        return array_map(static fn (SearchedTerm $term): string => $term->pattern(), $this->terms);
    }
}
