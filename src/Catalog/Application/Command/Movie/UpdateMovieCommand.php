<?php

declare(strict_types=1);

namespace App\Catalog\Application\Command\Movie;

/**
 * Changes a movie's metadata. A null field stays as it is; clearFields names nullable fields to clear.
 */
final readonly class UpdateMovieCommand
{
    /**
     * @param string       $publicId    the movie's public ID, as given
     * @param string[]|null $lockedFields full list of locked fields; null keeps the current locks
     * @param string[]|null $clearFields  nullable fields to clear
     */
    public function __construct(
        public string $publicId,
        public ?string $title = null,
        public ?int $year = null,
        public ?string $summary = null,
        public ?string $overview = null,
        public ?string $tagline = null,
        public ?int $runtime = null,
        public ?float $rating = null,
        public ?string $originalLanguage = null,
        public ?string $releaseDate = null,
        public ?array $lockedFields = null,
        public ?array $clearFields = null,
    ) {
    }
}
