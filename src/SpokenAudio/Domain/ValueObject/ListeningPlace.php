<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\ValueObject;

/** Where someone is in a book: in which file, how far into it, and at which time of the whole book. */
final readonly class ListeningPlace
{
    /**
     * @param string $file   as the timeline names it
     * @param int    $offset in milliseconds from the beginning of the file
     * @param int    $time   in milliseconds from the beginning of the book
     */
    public function __construct(
        public string $file,
        public int $offset,
        public int $time,
    ) {}
}
