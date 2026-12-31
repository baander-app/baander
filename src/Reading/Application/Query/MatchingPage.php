<?php

declare(strict_types=1);

namespace App\Reading\Application\Query;

use App\Shared\Domain\ValueObject\FoundLine;

/** A page that holds the searched words, with the line around them. */
final readonly class MatchingPage
{
    public function __construct(
        public int $page,
        public FoundLine $line,
    ) {
    }
}
