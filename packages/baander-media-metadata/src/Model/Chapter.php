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
