<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\DTO;

use App\Shared\Domain\Model\PublicId;

final readonly class Subscribed
{
    /** @param bool $isNew false when the library had the podcast already */
    public function __construct(
        public PublicId $show,
        public bool $isNew,
    ) {}
}
