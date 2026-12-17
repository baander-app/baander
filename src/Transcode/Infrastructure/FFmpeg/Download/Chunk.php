<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg\Download;

use InvalidArgumentException;

/**
 * One closed-GOP piece of a download's video: it starts at a source keyframe, or at a disc title's
 * entry, and holds the frames that present before the next chunk's start.
 */
final readonly class Chunk
{
    /**
     * @param int $start where the chunk starts, in microseconds from the source's start
     * @param int $frames how many frames the chunk holds
     */
    public function __construct(
        public int $index,
        public int $start,
        public int $frames,
    ) {
        if ($index < 0 || $start < 0 || $frames < 1) {
            throw new InvalidArgumentException('A chunk has an index, a start and at least one frame.');
        }
    }

    /** The start in seconds, exact to the microsecond. */
    public function startSeconds(): float
    {
        return $this->start / 1_000_000;
    }

    /** @return array{index: int, start: int, frames: int} */
    public function jsonSerialize(): array
    {
        return ['index' => $this->index, 'start' => $this->start, 'frames' => $this->frames];
    }
}
