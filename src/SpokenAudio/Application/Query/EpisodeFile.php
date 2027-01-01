<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Query;

use App\SpokenAudio\Domain\ValueObject\FileFailure;
use App\SpokenAudio\Domain\ValueObject\FileState;

/** How far the file of an episode is, for a member who waits for it. */
final readonly class EpisodeFile
{
    /** @param ?int $percent null while nobody knows its size */
    public function __construct(
        public FileState $state,
        public ?int $percent = null,
        public ?FileFailure $failure = null,
    ) {}

    public function isHere(): bool
    {
        return $this->state === FileState::Kept;
    }
}
