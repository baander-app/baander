<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\DTO;

use App\Shared\Domain\Model\Uuid;

/** What of some removed episodes is still to go once their transaction is committed. */
final readonly class RemovedEpisodes
{
    /**
     * @param list<string> $episodes public IDs, by which the files and parts of them are found
     * @param list<Uuid>   $images   that the episodes, or their show when it went with the last of them, showed
     */
    public function __construct(
        public array $episodes,
        public array $images,
    ) {}
}
