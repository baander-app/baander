<?php

declare(strict_types=1);

namespace App\Download\Domain\Model;

/** What took a paused download's slot. The values are stable API codes. */
enum PauseReason: string
{
    case LivePlayback = 'live_playback';
    case Estimate = 'estimate';
}
