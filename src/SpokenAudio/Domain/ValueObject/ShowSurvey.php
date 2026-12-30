<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\ValueObject;

/** What the episodes of a show say of it, of those that are there. */
final readonly class ShowSurvey
{
    /**
     * @param array{string, int}|null $album     the most frequent album tag, with the number of episodes that have it
     * @param array{string, int}|null $author    the same of the album artist, or else the artist
     * @param array{string, int}|null $feedUrl
     * @param ?string                 $coverHash that of the picture which most of them carry
     */
    public function __construct(
        public int $episodes = 0,
        public ?array $album = null,
        public ?array $author = null,
        public ?array $feedUrl = null,
        public ?string $coverHash = null,
        public bool $everyDayIsKnown = true,
    ) {}
}
