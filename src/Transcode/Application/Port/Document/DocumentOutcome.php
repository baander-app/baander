<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port\Document;

/** How a program that opened a PDF or a comic ended. Every value but `Done` lasts as long as the file and the server stay as they are. */
enum DocumentOutcome: string
{
    case Done = 'done';

    case Damaged = 'damaged';

    /** Only a password or a reader that enforces the publisher's rights opens the file. */
    case Encrypted = 'encrypted';

    /** The file needed more time, memory or output than a PDF program gets, or holds more than the server reads. */
    case LimitReached = 'limit_reached';

    /** The kernel cannot confine the programs, so none was started. */
    case ConfinementUnavailable = 'confinement_unavailable';
}
