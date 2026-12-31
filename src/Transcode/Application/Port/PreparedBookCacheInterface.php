<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port;

use App\Transcode\Application\DTO\PreparedBookCacheUsage;

/** The prepared books that the server keeps. */
interface PreparedBookCacheInterface
{
    public function usage(): PreparedBookCacheUsage;

    /** Deletes every prepared book and returns what was there. A book is prepared again when somebody opens it. */
    public function clear(): PreparedBookCacheUsage;
}
