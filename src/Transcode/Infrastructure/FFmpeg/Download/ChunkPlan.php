<?php

declare(strict_types=1);

namespace App\Transcode\Infrastructure\FFmpeg\Download;

use InvalidArgumentException;

/** A download's video as consecutive chunks, the first at the source's first keyframe. */
final readonly class ChunkPlan
{
    /**
     * @param non-empty-list<Chunk> $chunks
     * @param bool $constantRate whether every frame presents on the beat of the source's stated frame rate, some
     *                           of which may pass without a frame
     */
    public function __construct(public array $chunks, public bool $constantRate = true)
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

    /** The video's length in seconds, from its first frame to the end of its last, whatever frame rate the source states. */
    public function duration(): float
    {
        return array_sum(array_map(static fn (Chunk $chunk): int => $chunk->length, $this->chunks)) / 1_000_000;
    }

    /** The video's frames per second over its whole length. */
    public function frameRate(): float
    {
        return $this->frames() / $this->duration();
    }

    /** @return array{constantRate: bool, chunks: list<array{index: int, start: int, frames: int, length: int, secondFields: int, sourceBytes: int}>} */
    public function jsonSerialize(): array
    {
        return [
            'constantRate' => $this->constantRate,
            'chunks' => array_map(static fn (Chunk $chunk): array => $chunk->jsonSerialize(), $this->chunks),
        ];
    }

    /**
     * @param array<mixed> $plan
     *
     * @throws InvalidArgumentException when the data is not a plan
     */
    public static function fromArray(array $plan): self
    {
        $chunks = $plan['chunks'] ?? null;
        if (!is_array($chunks) || $chunks === [] || !is_bool($plan['constantRate'] ?? null)) {
            throw new InvalidArgumentException('Not a chunk plan.');
        }

        return new self(array_map(static fn (array $chunk): Chunk => new Chunk(
            $chunk['index'] ?? -1,
            $chunk['start'] ?? -1,
            $chunk['frames'] ?? 0,
            $chunk['length'] ?? 0,
            $chunk['secondFields'] ?? 0,
            $chunk['sourceBytes'] ?? 0,
        ), array_values($chunks)), $plan['constantRate']);
    }
}
