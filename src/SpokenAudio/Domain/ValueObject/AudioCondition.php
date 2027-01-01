<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\ValueObject;

/** Whether the audio of a file can be played, or why not. */
enum AudioCondition: string
{
    case Readable = 'readable';
    /** The feed of the show names the file, and the server does not have it now. */
    case Awaited = 'awaited';
    /** The file holds no audio of a known length. */
    case Damaged = 'damaged';
    /** What the file holds is another format than its name says, or none that a library plays. */
    case Unsupported = 'unsupported';
}
