<?php

declare(strict_types=1);

namespace App\Activity\Domain\Model;

use App\Shared\Domain\Model\Uuid;
use InvalidArgumentException;

final readonly class ViewingOrigin
{
    public function __construct(
        public Uuid $placementId,
        public ?Uuid $episodeId = null,
        public ?Uuid $movieId = null,
    ) {
        if (($episodeId === null) === ($movieId === null)) {
            throw new InvalidArgumentException('A viewing origin requires exactly one episode or movie.');
        }
    }
}
