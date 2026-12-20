<?php

declare(strict_types=1);

namespace App\Catalog\Application\Dto;

/** The movie or episode a video plays as, with what a file of it is named and tagged by. */
final readonly class VideoTitle
{
    /**
     * @param string  $title         the movie's title or the episode's name
     * @param ?int    $year          a movie's year, else its release date's year; an episode's air date's year
     * @param ?string $series        the series an episode belongs to; null for a movie
     * @param ?int    $seasonNumber  an episode's season number; null for a movie and for an episode outside a season
     * @param ?int    $episodeNumber an episode's number in its season; null for a movie and for an episode outside a season
     */
    public function __construct(
        public string $title,
        public ?int $year = null,
        public ?string $series = null,
        public ?int $seasonNumber = null,
        public ?int $episodeNumber = null,
    ) {
    }
}
