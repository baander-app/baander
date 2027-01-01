<?php

declare(strict_types=1);

namespace Baander\HttpClient;

enum DownloadEnd
{
    case Complete;
    /** The host still has the version that the caller knows, and sent nothing. */
    case Unchanged;
    /** The time was used up. What came is in the file, and the rest can follow. */
    case Paused;
}
