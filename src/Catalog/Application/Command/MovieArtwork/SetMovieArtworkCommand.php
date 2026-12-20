<?php

declare(strict_types=1);

namespace App\Catalog\Application\Command\MovieArtwork;

/**
 * Stores an image file as a movie's poster or backdrop and points the movie at it.
 */
final readonly class SetMovieArtworkCommand
{
    public function __construct(
        public string $publicId,
        public MovieArtworkKind $kind,
        public string $path,
    ) {
    }
}
