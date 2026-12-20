<?php

declare(strict_types=1);

namespace App\Catalog\Application\CommandHandler\MovieArtwork;

use App\Catalog\Application\Command\Cover\CoverImageView;
use App\Catalog\Application\Command\MovieArtwork\SetMovieArtworkCommand;
use App\Catalog\Application\Service\MovieArtwork\MovieArtworkStore;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final readonly class SetMovieArtworkHandler
{
    public function __construct(
        private MovieArtworkStore $artwork,
    ) {
    }

    #[AsMessageHandler]
    public function __invoke(SetMovieArtworkCommand $command): CoverImageView
    {
        return $this->artwork->set($command->publicId, $command->kind, $command->path);
    }
}
