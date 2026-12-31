<?php

declare(strict_types=1);

namespace App\Books\Domain\ValueObject;

/** A part of a section that the search finds as one: words that are searched together have to stand in it. */
final readonly class SearchPassage
{
    /**
     * @param int    $start the first character of the section that belongs to it
     * @param int    $end   the character behind the last one
     * @param string $text  as a ReadableText has it
     */
    public function __construct(public int $start, public int $end, public string $text)
    {
    }
}
