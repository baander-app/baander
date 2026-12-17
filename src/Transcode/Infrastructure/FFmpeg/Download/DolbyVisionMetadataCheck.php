<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg\Download;

use App\Transcode\Infrastructure\FFmpeg\ProcessExecutor;
use Closure;
use RuntimeException;

/**
 * Checks that each frame of a Dolby Vision profile 5 chunk decodes with its reshaping metadata
 * before the chunk is encoded. FFmpeg's decoder passes a frame whose RPU fails to parse on without
 * the metadata, and libplacebo leaves that frame in IPT-PQ-c2.
 */
final class DolbyVisionMetadataCheck
{
    private const int TIMEOUT_SECONDS = 4 * 3600;

    /**
     * @param Closure(): bool $proceed
     * @return bool false when the check was stopped
     *
     * @throws RuntimeException when the chunk's frames do not decode, or a frame lacks its metadata
     */
    public static function run(DownloadCommandBuilder $commands, DownloadVideo $video, Chunk $chunk, int $threads, Closure $proceed): bool
    {
        if (!$video->picture->profile5()) {
            return true;
        }
        $result = ProcessExecutor::exec($commands->dolbyVisionFrames($video, $chunk, $threads), self::TIMEOUT_SECONDS, $proceed);
        if ($result['code'] !== 0) {
            return $proceed() ? throw new RuntimeException(sprintf('The frames from frame %d did not decode: %s', $chunk->start, trim($result['error']))) : false;
        }
        $carried = preg_match_all('/^frame=(\d+)$/m', $result['output'], $counts) > 0 ? (int) end($counts[1]) : 0;

        return $carried === $chunk->frames || throw new RuntimeException(sprintf(
            '%d of the %d frames from frame %d carry no Dolby Vision metadata: their RPU did not parse.',
            $chunk->frames - $carried,
            $chunk->frames,
            $chunk->start,
        ));
    }
}
