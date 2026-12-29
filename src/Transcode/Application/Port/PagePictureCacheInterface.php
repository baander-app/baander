<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port;

use App\Transcode\Application\DTO\PagePictureCacheUsage;

/** The pictures of PDF pages that the server keeps. */
interface PagePictureCacheInterface
{
    public function usage(): PagePictureCacheUsage;

    /** Deletes every picture and returns what was there. A page is drawn again when it is asked for. */
    public function clear(): PagePictureCacheUsage;
}
