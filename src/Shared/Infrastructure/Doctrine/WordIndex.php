<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Doctrine;

use App\Shared\Domain\ValueObject\SearchedTerm;
use App\Shared\Domain\ValueObject\SearchedWords;
use App\Shared\Infrastructure\Doctrine\Platform\QueryTimeExceeded;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/** Looks up what a member searches in a PGroonga index with the tokenizer TokenNgram and the normalizer NormalizerNFKC150. */
final readonly class WordIndex
{
    /**
     * In Groonga's query syntax words with a space between them all have to match. `*` finds what begins
     * with a word; the word itself stands beside it, which counts whole words twice and finds a word of
     * letters and digits, whose parts the index keeps apart. A quoted term is a phrase, whose words follow
     * one another in the index. Letters and digits need no escape, and the operator OR is in upper case.
     *
     * @param bool $isIndexedText whether the table keeps the text as an IndexedText has it
     */
    public static function query(SearchedWords $words, bool $isIndexedText = false): string
    {
        $anySpelling = static function (SearchedTerm $term) use ($isIndexedText): string {
            $terms = [];
            foreach ($term->spellings as $spelling) {
                $stored = $isIndexedText ? IndexedText::of($spelling) : $spelling;
                $terms[] = $term->isQuoted || str_contains($stored, ' ') ? '"' . addcslashes($stored, '"\\') . '"' : $stored;
                if ($term->findsBeginnings($spelling) && !str_contains($stored, ' ')) {
                    $terms[] = $stored . '*';
                }
            }

            return '(' . implode(' OR ', array_unique($terms)) . ')';
        };

        return implode(' ', array_map($anySpelling, $words->terms));
    }

    /**
     * Runs the query by index scans alone. The planner prefers a sequential scan on a table of a few rows, where
     * the operator then compares by its own rules instead of the index's, and no row has a score. On a table of
     * many it takes a parallel bitmap scan, whose workers do not share the scores and answer most of them as 0. With
     * its usual threshold Groonga looks for beginnings when no row holds the whole word, so that a short
     * word would find more the fewer rows there are.
     *
     * @param array<string, mixed>                            $parameters
     * @param array<string, ArrayParameterType|ParameterType> $types
     *
     * @return list<array<string, mixed>>
     *
     * @throws QueryTimeExceeded after five seconds
     */
    public static function rows(Connection $connection, string $sql, array $parameters, array $types = []): array
    {
        return $connection->transactional(static function (Connection $connection) use ($sql, $parameters, $types): array {
            // Below the limit of the web server's connections: its worker answers nobody else meanwhile.
            $connection->executeStatement("SET LOCAL statement_timeout = '5s'");
            $connection->executeStatement('SET LOCAL enable_seqscan = off');
            $connection->executeStatement('SET LOCAL enable_bitmapscan = off');
            $connection->executeStatement('SET LOCAL pgroonga.match_escalation_threshold = -1');

            return $connection->fetchAllAssociative($sql, $parameters, $types);
        });
    }
}
