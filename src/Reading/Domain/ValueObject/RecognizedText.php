<?php

declare(strict_types=1);

namespace App\Reading\Domain\ValueObject;

use App\Shared\Domain\ValueObject\SearchedWords;

/** The text that a search looks through, made of the words that were recognized on a page. */
final readonly class RecognizedText
{
    /** @param list<array{text: string, box: array{int, int, int, int}, line: int, block: int}> $words as they were recognized */
    public static function of(int $page, array $words): string
    {
        $text = '';
        $last = null;
        foreach (PageWords::read($page, $words, SearchedWords::in(''))->words as $word) {
            $between = match (true) {
                $last === null, $last->continues => '',
                $last->block !== $word->block => "\n\n",
                $last->line !== $word->line => "\n",
                default => ' ',
            };
            $text .= $between . $word->text;
            $last = $word;
        }

        return $text;
    }
}
