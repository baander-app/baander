<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query\Album;

/** Lists the groups of albums in one library that look like duplicates. */
final readonly class ListAlbumDuplicatesQuery
{
    public function __construct(
        /** The library's public ID or slug. */
        public string $library,
    ) {
    }
}
