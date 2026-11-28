<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg;

final class SourceDecodeFailure
{
    public static function matches(int $exitCode, string $diagnostic): bool
    {
        return $exitCode > 0 && preg_match(
            '/invalid data found when processing input|error while decoding|error decoding|invalid nal unit|moov atom not found|ebml header parsing failed|corrupt decoded frame|matches no streams|does not contain any stream/i',
            $diagnostic,
        ) === 1;
    }
}
