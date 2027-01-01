<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\DTO;

use App\Shared\Domain\Model\Uuid;

final readonly class PodcastLibrary
{
    /** @param bool $isKept whether the server gets the files of the library itself, so that it takes podcasts from feeds */
    public function __construct(
        public Uuid $id,
        public bool $isKept,
    ) {}
}
