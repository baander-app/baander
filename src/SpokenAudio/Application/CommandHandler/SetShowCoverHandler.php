<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\CommandHandler;

use App\SpokenAudio\Application\Command\SetShowCoverCommand;
use App\SpokenAudio\Application\Exception\InvalidCorrectionException;
use App\SpokenAudio\Application\Exception\PodcastNotFoundException;
use App\SpokenAudio\Application\Service\CoverPicture;
use App\SpokenAudio\Application\Service\PodcastCovers;
use App\SpokenAudio\Domain\Repository\PodcastRepositoryInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final readonly class SetShowCoverHandler
{
    public function __construct(
        private PodcastRepositoryInterface $podcasts,
        private PodcastCovers $covers,
    ) {}

    #[AsMessageHandler]
    public function __invoke(SetShowCoverCommand $command): void
    {
        $show = $this->podcasts->findShowByPublicId($command->show) ?? throw PodcastNotFoundException::show($command->show);
        $this->covers->choose($show, CoverPicture::fromFile($command->path) ?? throw InvalidCorrectionException::because('cover'));
    }
}
