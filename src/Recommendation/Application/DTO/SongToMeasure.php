<?php

declare(strict_types=1);

namespace App\Recommendation\Application\DTO;

/** A song whose file has not been measured in its present state. */
final readonly class SongToMeasure
{
    public function __construct(
        public string $id,
        public string $libraryId,
        public string $path,
        public ?int $streamIndex,
        public ?float $seconds,
        public ?string $fileHash,
    ) {
    }
}
