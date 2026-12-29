<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\ValueObject;

/** What the tags of an audio file say of the book and of the file's place in it. */
final readonly class AudioTags
{
    /**
     * @param list<string> $artists
     * @param list<string> $albumArtists
     * @param list<string> $narrators    or the composers, where many programs keep them
     * @param ?string      $date         as the tag writes it, beginning with the year
     */
    public function __construct(
        public ?string $album = null,
        public ?string $title = null,
        public ?string $subtitle = null,
        public array $artists = [],
        public array $albumArtists = [],
        public array $narrators = [],
        public ?int $track = null,
        public ?int $disc = null,
        public ?string $series = null,
        public ?string $part = null,
        public ?string $date = null,
        public ?string $publisher = null,
        public ?string $description = null,
        public ?string $asin = null,
        public ?string $isbn = null,
    ) {}

    /** @return array<string, int|string|list<string>> the tags that the file has */
    public function toArray(): array
    {
        return array_filter(get_object_vars($this), static fn (mixed $value): bool => $value !== null && $value !== []);
    }

    /** @param array<string, mixed> $tags what toArray() gave */
    public static function fromArray(array $tags): self
    {
        return new self(...$tags);
    }
}
