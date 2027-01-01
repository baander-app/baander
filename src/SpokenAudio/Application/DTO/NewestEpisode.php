<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\DTO;

use App\Shared\Domain\Model\PublicId;

final readonly class NewestEpisode
{
    /** @param int $count how many episodes are as new, this one included */
    public function __construct(
        public PublicId $id,
        public string $title,
        public int $count,
    ) {}
}
