<?php

declare(strict_types=1);

namespace App\Catalog\Application\Service;

/** One page of a kind of search result. */
final readonly class SubsonicPage
{
    public function __construct(
        public int $size,
        public int $offset,
    ) {
    }
}
