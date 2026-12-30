<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\Transcode;

use RuntimeException;

/** The source itself is at fault, so another attempt at the same file would end the same way. */
final class RejectedAudioSourceException extends RuntimeException
{
}
