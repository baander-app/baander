<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg\Download;

use RuntimeException;

/** A download's chunks or the file they joined into failed a check, named by its reason. */
final class DownloadJoinFailure extends RuntimeException
{
    public function __construct(public readonly DownloadJoinError $error, string $detail)
    {
        parent::__construct(sprintf('%s: %s', $error->value, $detail));
    }

    public static function chunkFrames(Chunk $chunk, int $frames): self
    {
        return new self(DownloadJoinError::ChunkFrames, sprintf('chunk %d holds %d frames, its plan %d', $chunk->index, $frames, $chunk->frames));
    }
}
