<?php

declare(strict_types=1);

namespace App\Reading\Application\Query;

use App\Reading\Domain\ValueObject\PageLine;

/** A page that holds the searched words, with the line around them. */
final readonly class MatchingPage
{
    public function __construct(
        public int $page,
        public PageLine $line,
    ) {
    }
}
