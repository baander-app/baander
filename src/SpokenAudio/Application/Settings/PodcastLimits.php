<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Settings;

/** What no administrator sets. */
final class PodcastLimits
{
    /** An hour of speech has about 60 MB, and six hours without compression 2 GB. */
    public const int FILE_BYTES = 2 * 1024 ** 3;

    /** What stays free on the disk, for the database and the logs beside it. */
    public const int FREE_BYTES = 1024 ** 3;

    /** Assumed for a file whose feed states no size. */
    public const int USUAL_BYTES = 100 * 1024 ** 2;
}
