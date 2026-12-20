<?php

declare(strict_types=1);

namespace App\Catalog\Application\CommandHandler\MovieArtwork;

use App\Catalog\Application\Command\MovieArtwork\RemoveMovieArtworkCommand;
use App\Catalog\Application\Service\MovieArtwork\MovieArtworkStore;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final readonly class RemoveMovieArtworkHandler
{
    public function __construct(
        private MovieArtworkStore $artwork,
    ) {
    }

    #[AsMessageHandler]
    public function __invoke(RemoveMovieArtworkCommand $command): void
    {
        $this->artwork->remove($command->publicId, $command->kind);
    }
}
