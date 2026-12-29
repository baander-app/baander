<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\ValueObject;

/** What the names of a book's folders and files say of it. The title is null when none of them names the book. */
final readonly class BookName
{
    /** @param ?string $place in the series, such as `2` or `2.5` */
    public function __construct(
        public ?string $title,
        public ?string $author = null,
        public ?string $series = null,
        public ?string $place = null,
        public ?int $year = null,
        public ?string $narrator = null,
        public ?string $asin = null,
    ) {}

    /** The series that the book's own name states wins over that of the folder. */
    public function writtenBy(string $author, ?string $series = null): self
    {
        return clone($this, ['author' => $author, 'series' => $this->series ?? $series]);
    }
}
