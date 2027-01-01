<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\DTO;

final readonly class BroughtList
{
    /**
     * @param int $found how many podcasts the list has
     * @param int $known how many of them the library had already
     * @param int $added how many the server subscribes to now
     */
    public function __construct(
        public int $found,
        public int $known,
        public int $added,
    ) {}
}
