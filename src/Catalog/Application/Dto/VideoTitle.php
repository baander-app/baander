<?php

declare(strict_types=1);

namespace App\Catalog\Application\Dto;

use App\Shared\Domain\Model\PublicId;

/** The movie, episode or extra a video plays as, with what a file of it is named and tagged by. */
final readonly class VideoTitle
{
    /**
     * @param PublicId $id           the movie's, the episode's, or the public ID of the extra's placement
     * @param string  $title         the movie's title or the episode's name; an extra, which has no name of its own, is
     *                               named by its kind or its disc title number, after the movie's title if it is a movie's
     * @param string  $filename      the video's file as its library names it, without its folder
     * @param ?int    $year          a movie's year, else its release date's year; an episode's air date's year
     * @param ?string $series        the series an episode or an extra belongs to; null for a movie and its extras
     * @param ?int    $seasonNumber  an episode's season number; null for any other title and for an episode outside a season
     * @param ?int    $episodeNumber an episode's number in its season; null for any other title and for an episode outside a season
     * @param ?string $date          a movie's year, else its release date; an episode's air date, as YYYY or YYYY-MM-DD
     * @param ?string $posterUrl     the movie's or the series' poster: an image route of this server, or a provider's address
     */
    public function __construct(
        public VideoTitleKind $kind,
        public PublicId $id,
        public string $title,
        public string $filename,
        public ?int $year = null,
        public ?string $series = null,
        public ?int $seasonNumber = null,
        public ?int $episodeNumber = null,
        public ?string $date = null,
        public ?string $posterUrl = null,
    ) {
    }
}
