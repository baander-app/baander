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
    /** The share of its frames an encoded chunk may lack: what a damaged stretch of the source leaves undecoded. */
    private const float MOST_MISSING = 0.1;

    /**
     * @param int $start where the chunk starts, in microseconds from the source's start
     * @param int $frames how many frames the chunk holds
     * @param int $length how long after its first frame the next chunk's first frame presents, in
     *                    microseconds; the last chunk lasts until its last frame ends
     * @param int $secondFields the packets beside those of the frames that hold the second field of an H.264 frame
     * @param int $sourceBytes what the chunk's packets take in the source; zero when not measured
     */
    public function __construct(
        public int $index,
        public int $start,
        public int $frames,
        public int $length,
        public int $secondFields = 0,
        public int $sourceBytes = 0,
    ) {
        if ($index < 0 || $start < 0 || $frames < 1 || $length < 1 || $secondFields < 0 || $sourceBytes < 0) {
            throw new InvalidArgumentException('A chunk has an index, a start, at least one frame and a length.');
        }
    }

    public function withSourceBytes(int $bytes): self
    {
        return clone($this, ['sourceBytes' => $bytes]);
    }

    /** How many packets of the source the chunk covers, which its encode never holds more frames than. */
    public function packets(): int
    {
        return $this->frames + $this->secondFields;
    }

    /**
     * Whether an encode of the chunk with this many frames is complete. A few frames missing are the
     * source's damage: the frame before them stays on screen, and the frames after keep their time.
     */
    public function completes(int $frames): bool
    {
        return $frames >= $this->frames * (1 - self::MOST_MISSING) && $frames <= $this->packets();
    }

    public function seconds(): float
    {
        return $this->length / 1_000_000;
    }

    /** The start in seconds, exact to the microsecond. */
    public function startSeconds(): float
    {
        return $this->start / 1_000_000;
    }

    /** @return array{index: int, start: int, frames: int, length: int, secondFields: int, sourceBytes: int} */
    public function jsonSerialize(): array
    {
        return [
            'index' => $this->index,
            'start' => $this->start,
            'frames' => $this->frames,
            'length' => $this->length,
            'secondFields' => $this->secondFields,
            'sourceBytes' => $this->sourceBytes,
        ];
    }
}
