<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg\Download;

use InvalidArgumentException;

/** A download's video as consecutive chunks, the first at the source's first keyframe. */
final readonly class ChunkPlan
{
    /** @param non-empty-list<Chunk> $chunks */
    public function __construct(public array $chunks)
    {
        $previous = null;
        foreach ($chunks as $position => $chunk) {
            if ($chunk->index !== $position || ($previous !== null && $chunk->start <= $previous->start)) {
                throw new InvalidArgumentException('A plan numbers its chunks from zero in ascending start order.');
            }
            $previous = $chunk;
        }
    }

    /** Where the video starts, in seconds from the source's start; the audio, subtitles and chapters align to it. */
    public function start(): float
    {
        return $this->chunks[0]->startSeconds();
    }

    public function frames(): int
    {
        return array_sum(array_map(static fn (Chunk $chunk): int => $chunk->frames, $this->chunks));
    }

    /** @return list<array{index: int, start: int, frames: int}> */
    public function jsonSerialize(): array
    {
        return array_map(static fn (Chunk $chunk): array => $chunk->jsonSerialize(), $this->chunks);
    }

    /** @param list<array{index: int, start: int, frames: int}> $chunks */
    public static function fromArray(array $chunks): self
    {
        return new self(array_map(static fn (array $chunk): Chunk => new Chunk($chunk['index'], $chunk['start'], $chunk['frames']), $chunks));
    }
}
