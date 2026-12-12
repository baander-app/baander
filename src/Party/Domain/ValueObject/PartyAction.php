<?php

declare(strict_types=1);

namespace App\Party\Domain\ValueObject;

/**
 * What a member asks of the party timeline: the playback controls, the host's two settings,
 * and stepping out of the party or back into it.
 */
enum PartyAction: string
{
    case Play = 'play';
    case Pause = 'pause';
    case Seek = 'seek';
    case Skip = 'skip';
    case Start = 'start';
    case CancelCountdown = 'cancel_countdown';
    case SetSharedControl = 'set_shared_control';
    case SetWaitForEveryone = 'set_wait_for_everyone';
    case StepOut = 'step_out';
    case Return = 'return';

    /** The controls a member sends as a playback command; stepping out and back have messages of their own. */
    public function isControl(): bool
    {
        return $this !== self::StepOut && $this !== self::Return;
    }
}
