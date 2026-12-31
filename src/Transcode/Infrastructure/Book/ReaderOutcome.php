<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Book;

/** How the reader of books ends, as its exit status. PHP itself ends with 1, 2, 254 or 255 when it cannot run a script. */
enum ReaderOutcome: int
{
    case Done = 0;
    case Damaged = 10;
    case Protected = 11;
    case LimitReached = 12;
    /** Something that the reader does not expect, which it names on standard error. */
    case Fault = 13;
    /** A file took not all that was written to it, which says nothing about the book. */
    case NoSpace = 14;
}
