<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\ValueObject;

/** Times are milliseconds from the beginning of what the chapter belongs to, a file or the whole book. */
final readonly class Chapter
{
    /** The end of a last chapter whose file states only where it begins. */
    public const int OPEN_END = PHP_INT_MAX;

    /** @param ?string $title null when nothing names the chapter */
    public function __construct(
        public ?string $title,
        public int $start,
        public int $end,
    ) {}
}
