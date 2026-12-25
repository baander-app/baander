<?php

declare(strict_types=1);

namespace App\Download\Domain\Model;

/** A part of a member's downloads that can be listed by itself. The values are stable API codes. */
enum DownloadGroup: string
{
    /** The server prepares the download or keeps its file. */
    case Kept = 'kept';
    /** It ended without a device having the file, and not by the member's own wish. */
    case Undelivered = 'undelivered';
}
