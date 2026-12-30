<?php

declare(strict_types=1);

namespace App\Transcode\Application\Exception;

/**
 * Nothing can be sent after the whole start wait: every audio slot stayed busy, so no worker
 * began the admitted rendition, or a stream copy still runs. The work goes on or keeps its place
 * in the queue; a retry of the same request follows it instead of admitting it again.
 *
 * Preparing a conversion throws it when the member has as many unfinished ones as one may have;
 * a retry prepares it once one of them is finished.
 */
final class AudioRenditionBusyException extends \RuntimeException
{
    /** Most audio renditions finish within seconds, freeing a slot. */
    public const int RETRY_AFTER_SECONDS = 5;
}
