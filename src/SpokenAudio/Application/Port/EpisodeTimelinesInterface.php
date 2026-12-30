<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Port;

use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Domain\ValueObject\BookTimeline;

interface EpisodeTimelinesInterface
{
    /** What a player gets of an episode: its one file, named by the public ID of the episode. Null while the file is gone or does not play. */
    public function of(Uuid $episode): ?BookTimeline;
}
