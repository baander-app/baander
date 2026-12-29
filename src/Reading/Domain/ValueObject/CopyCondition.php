<?php

declare(strict_types=1);

namespace App\Reading\Domain\ValueObject;

/** Whether the pages of a file can be read, as its import found it. */
enum CopyCondition: string
{
    case Readable = 'readable';
    /** The PDF cannot be read, or reading it passed the limits of the programs. */
    case Damaged = 'damaged';
    case Encrypted = 'encrypted';
    /** The server that imported the file cannot open PDF files safely. */
    case Unsupported = 'unsupported';
}
