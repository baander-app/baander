<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\DTO;

use App\Shared\Domain\Model\Uuid;

/** What of a removed show is still to go once its transaction is committed. */
final readonly class RemovedShow
{
    /**
     * @param list<string> $episodes public IDs, by which the files and parts of them are found
     * @param list<Uuid>   $images   that the show and its episodes showed
     */
    public function __construct(
        public array $episodes,
        public array $images,
    ) {}
}
