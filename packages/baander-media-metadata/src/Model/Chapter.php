<?php

declare(strict_types=1);

namespace Baander\MediaMetadata\Model;

final readonly class Chapter
{
    /** Tools leave shorter remainders behind when they cut a file. */
    private const float SHORTEST = 0.1;

    /** @param float $endSeconds infinite for a last chapter whose file states no end for it */
    public function __construct(
        public string $title,
        public float $startSeconds,
        public float $endSeconds,
    ) {
    }

    /**
     * Chapters of a format that states only where each one begins.
     *
     * @param list<array{string, float}> $beginnings title and beginning in seconds
     *
     * @return list<self>
     */
    public static function fromBeginnings(array $beginnings): array
    {
        usort($beginnings, static fn (array $one, array $other): int => $one[1] <=> $other[1]);

        return array_map(
            static fn (int $index, array $chapter): self => new self($chapter[0], $chapter[1], $beginnings[$index + 1][1] ?? INF),
            array_keys($beginnings),
            $beginnings,
        );
    }

    /**
     * The chapters in the order of time, none of them past the end of the file.
     *
     * @param list<self> $chapters
     *
     * @return list<self>
     */
    public static function within(array $chapters, float $length): array
    {
        $clipped = array_map(
            static fn (self $chapter): self => new self($chapter->title, max(0.0, $chapter->startSeconds), min($length, $chapter->endSeconds)),
            $chapters,
        );
        $kept = array_values(array_filter($clipped, static fn (self $chapter): bool => $chapter->endSeconds - $chapter->startSeconds >= self::SHORTEST));
        usort($kept, static fn (self $one, self $other): int => $one->startSeconds <=> $other->startSeconds);

        return $kept;
    }
}
