<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\DTO;

/** What follows a turn of fetching. */
enum TurnEnd
{
    case Next;
    /** No file is asked for, or those that are belong to rows that somebody else writes at the moment. */
    case Nothing;
    /** There is no room for a file, and so hardly for the others. */
    case NoRoom;
    /** Another worker runs a turn. */
    case Busy;
}
