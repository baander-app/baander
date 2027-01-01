<?php

declare(strict_types=1);

namespace App\Catalog\Application\CommandHandler\Movie;

use App\Catalog\Application\Command\CatalogDeletionResult;
use App\Catalog\Application\Command\Movie\DeleteMovieCommand;
use App\Catalog\Application\Service\CatalogInput;
use App\Catalog\Application\Service\CoverImageDiscarder;
use App\Catalog\Application\Service\MovieArtwork\UploadedMovieArtwork;
use App\Catalog\Application\Port\MoviePortInterface;
use App\Catalog\Domain\Repository\VideoRepositoryInterface;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Application\Port\DeletedTitles;
use App\Shared\Application\Service\DeletionTransaction;
use App\Shared\Application\Service\TitleDeletionLocks;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Deletes a movie with the video records nothing else links. Its uploaded poster and backdrop are
 * deleted after the commit, so a rollback leaves the movie with them.
 */
final readonly class DeleteMovieHandler
{
    public function __construct(
        private MoviePortInterface $movies,
        private VideoRepositoryInterface $videos,
        private DeletionTransaction $deletions,
        private UploadedMovieArtwork $artwork,
        private CoverImageDiscarder $discarder,
        private TitleDeletionLocks $locks,
    ) {
    }

    /**
     * @throws InvalidInputException when the public ID is malformed
     * @throws NotFoundException     when no movie has the public ID
     */
    #[AsMessageHandler]
    public function __invoke(DeleteMovieCommand $command): CatalogDeletionResult
    {
        $movie = $this->movies->findByPublicId(CatalogInput::publicId($command->publicId))
            ?? throw new NotFoundException(sprintf('Movie "%s" not found.', $command->publicId));
        $uploads = $this->artwork->all($movie);
        $videos = $this->deletions->ofTitles(function () use ($movie): \Closure {
            $titles = fn (): DeletedTitles => new DeletedTitles(movies: [$movie->getId()], videos: $this->videos->onlyInMovie($movie->getId()));
            $this->locks->lockHolders($titles());
            $videoIds = $this->videos->lockMovieForDelete($movie->getId());
            // Another movie with one of the files can have gone while this transaction waited for the file.
            $this->locks->lockRows($titles());

            return function () use ($movie, $videoIds): int {
                $this->movies->delete($movie);

                return $this->videos->deleteUnlinked($videoIds);
            };
        });

        foreach ($uploads as $image) {
            $this->discarder->discard($image->getId());
        }

        return CatalogDeletionResult::of(['movies' => 1, 'videos' => $videos]);
    }
}
