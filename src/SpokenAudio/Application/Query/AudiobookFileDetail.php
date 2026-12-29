<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Query;

use App\SpokenAudio\Domain\ValueObject\AudioCondition;

final readonly class AudiobookFileDetail
{
    /**
     * @param string $path      below the folder of the library
     * @param int    $length    in milliseconds
     * @param ?int   $position  counted from 1 among the files that play; null for one that does not
     * @param bool   $available whether the last scan found the file
     */
    public function __construct(
        public string $publicId,
        public string $path,
        public int $size,
        public int $length,
        public ?int $position,
        public AudioCondition $condition,
        public bool $available,
    ) {}
}
