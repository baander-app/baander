<?php

declare(strict_types=1);

namespace App\Catalog\Application\Command\MovieArtwork;

/**
 * Clears a movie's poster or backdrop and deletes the image file when it was uploaded for the movie.
 */
final readonly class RemoveMovieArtworkCommand
{
    public function __construct(
        public string $publicId,
        public MovieArtworkKind $kind,
    ) {
    }
}
