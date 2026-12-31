<?php

declare(strict_types=1);

namespace App\Books\Domain\ValueObject;

/** Whether a book can be opened from a file, as its import found it. */
enum BookCondition: string
{
    case Readable = 'readable';
    /** The file is no book, holds nothing to read, or reading it passed the limits of the programs. */
    case Damaged = 'damaged';
    /** The file is protected against copying. Fonts that are only scrambled are no protection. */
    case Protected = 'protected';
    /** The server that imported the file cannot open such files safely. */
    case Unsupported = 'unsupported';
}
