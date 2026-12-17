<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg;

/**
 * `HW_BITRATE_MULTIPLIER` is not a finite number above 0. The media worker's encoder check reads it at
 * start, so the worker stops there instead of scaling a stream encode's rates by it.
 */
final class InvalidBitrateMultiplier extends \InvalidArgumentException
{
    public const string REASON = 'invalid_bitrate_multiplier';

    public function __construct(float $multiplier)
    {
        // PHP 8.5 warns when it casts NAN to a string.
        parent::__construct(sprintf('HW_BITRATE_MULTIPLIER must be a finite number above 0, not %s.', is_nan($multiplier) ? 'NAN' : $multiplier));
    }
}
