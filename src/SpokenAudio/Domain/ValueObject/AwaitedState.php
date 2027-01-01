<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\ValueObject;

/** Where a podcast of a list stands that is no subscription yet. */
enum AwaitedState: string
{
    /** The server has still to ask for it. */
    case Waiting = 'waiting';

    /** It could not be added, and the member has not removed the note. */
    case Refused = 'refused';
}
