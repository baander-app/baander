<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\ValueObject;

/** How far the server is with the file of an episode that a feed names. */
enum FileState: string
{
    /** Nobody asked for it, or it had to make room. */
    case None = 'none';
    case Asked = 'asked';
    case Fetching = 'fetching';
    case Kept = 'kept';
    case Failed = 'failed';
}
