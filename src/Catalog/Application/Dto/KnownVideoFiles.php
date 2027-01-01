<?php

declare(strict_types=1);

namespace App\Catalog\Application\Dto;

use App\Shared\Domain\Model\Uuid;

/** What the catalog knew of the files of a batch before the first of them was written. */
final readonly class KnownVideoFiles
{
    /**
     * @param string                    $root     the folder of the library
     * @param array<string, Uuid>       $titles   the series or movies of which the batch found files, by the folder in which they are now
     * @param array<string, list<Uuid>> $assigned the videos that an administrator gave their place, the latest first, by the path at which they were
     * @param array<string, true>       $arrivals the folders into which known files came from another one
     */
    public function __construct(
        public string $root,
        public array $titles,
        public array $assigned,
        public array $arrivals = [],
    ) {}
}
