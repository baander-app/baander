<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Command;

use App\Shared\Domain\Model\PublicId;

/** Corrects fields of a podcast episode for good: no import changes them afterwards. */
final readonly class CorrectEpisodeCommand
{
    public function __construct(public PublicId $episode, public EpisodeChange $change) {}
}
