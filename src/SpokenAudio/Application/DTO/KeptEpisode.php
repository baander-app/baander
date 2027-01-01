<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\DTO;

use App\Shared\Domain\Model\Uuid;

/** An episode whose file the server fetched. */
final readonly class KeptEpisode
{
    public function __construct(
        public Uuid $episode,
        public Uuid $library,
        public Uuid $show,
        public int $size,
        public string $path,
    ) {}
}
