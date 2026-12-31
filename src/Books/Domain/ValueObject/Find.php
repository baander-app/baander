<?php

declare(strict_types=1);

namespace App\Books\Domain\ValueObject;

use App\Shared\Domain\ValueObject\FoundLine;

/** Words that a search found close together in a section, with the line that shows them. */
final readonly class Find
{
    /** @param non-empty-list<array{int, int}> $words the first character of each word or phrase, and the one behind its last */
    public function __construct(public int $section, public array $words, public FoundLine $line)
    {
    }

    public function place(): Place
    {
        return new Place($this->section, $this->words[0][0]);
    }
}
