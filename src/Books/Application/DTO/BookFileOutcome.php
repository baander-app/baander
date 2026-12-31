<?php

declare(strict_types=1);

namespace App\Books\Application\DTO;

/** What the transaction did with a file that the scan found. */
enum BookFileOutcome
{
    case Filed;
    /** The file changed since the scan saw it; the next scan publishes it again. */
    case Outdated;
    /** A delete with files holds the library. */
    case Held;
    /** No stored file has the contents any more, so the file has to be read first. */
    case Unread;
}
