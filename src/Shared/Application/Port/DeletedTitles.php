<?php

declare(strict_types=1);

namespace App\Shared\Application\Port;

use App\Shared\Domain\Model\Uuid;

/** What a transaction is about to delete, for the contexts that keep members' rows of it. */
final readonly class DeletedTitles
{
    /**
     * @param list<Uuid> $songs
     * @param list<Uuid> $movies
     * @param list<Uuid> $episodes
     * @param list<Uuid> $videos
     */
    public function __construct(
        public array $songs = [],
        public array $movies = [],
        public array $episodes = [],
        public array $videos = [],
    ) {
    }
}
