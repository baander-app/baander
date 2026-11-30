<?php

declare(strict_types=1);

namespace App\Activity\Application\Port;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

interface MovieLovePortInterface
{
    /** @return list<PublicId> */
    public function candidates(Uuid $member, int $offset, int $limit): array;

    /**
     * @param list<Uuid> $movies
     * @return list<string>
     */
    public function lovedMovieIds(Uuid $member, array $movies): array;

    public function set(Uuid $member, Uuid $movie, bool $loved): void;
}
