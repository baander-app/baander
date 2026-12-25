<?php

declare(strict_types=1);

namespace App\Catalog\Application\Service\MovieArtwork;

use App\Catalog\Application\Command\MovieArtwork\MovieArtworkKind;
use App\Catalog\Application\Service\CatalogInput;
use App\Catalog\Domain\Model\Movie;
use App\Media\Application\Port\ImagePortInterface;
use App\Media\Domain\Model\Image;
use App\Shared\Application\Exception\InvalidInputException;

/**
 * Finds the poster and backdrop uploaded for a movie. Those belong to the movie alone and are
 * stored under its own artwork path; an image from a provider or from a file beside the video is not
 * the movie's to delete.
 */
final readonly class UploadedMovieArtwork
{
    public function __construct(
        private ImagePortInterface $images,
    ) {
    }

    /** @return list<Image> */
    public function all(Movie $movie): array
    {
        return array_map(
            fn (MovieArtworkKind $kind): ?Image => $this->find($movie, $kind),
            MovieArtworkKind::cases(),
        ) |> array_filter(...) |> array_values(...);
    }

    /** The image uploaded for this movie's slot, if the stored URL names one of its uploads. */
    public function find(Movie $movie, MovieArtworkKind $kind): ?Image
    {
        $url = $kind === MovieArtworkKind::Poster ? $movie->getPosterUrl() : $movie->getBackdropUrl();
        if ($url === null || preg_match('#^/api/images/([^/?]+)/file(?:\\?.*)?$#D', $url, $matches) !== 1) {
            return null;
        }
        try {
            $imagePublicId = CatalogInput::publicId($matches[1]);
        } catch (InvalidInputException) {
            return null;
        }
        $image = $this->images->findByPublicId($imagePublicId);
        if ($image === null || $image->getImageableType() !== 'movie') {
            return null;
        }
        $prefix = sprintf('images/movie/%s/', $movie->getId()->toString());

        return str_starts_with($image->getPath(), $prefix) ? $image : null;
    }
}
