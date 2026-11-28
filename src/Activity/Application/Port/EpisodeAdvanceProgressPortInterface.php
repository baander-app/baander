<?php

declare(strict_types=1);

namespace App\Activity\Application\Port;

use App\Activity\Application\DTO\EpisodeAdvanceProgress;

interface EpisodeAdvanceProgressPortInterface
{
    /** Called once within the transaction committing an applied playback acknowledgement. */
    public function acknowledge(EpisodeAdvanceProgress $progress): void;
}
