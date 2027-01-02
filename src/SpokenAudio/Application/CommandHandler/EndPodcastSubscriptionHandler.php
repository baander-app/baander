<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\CommandHandler;

use App\SpokenAudio\Application\Command\EndPodcastSubscriptionCommand;
use App\SpokenAudio\Application\Exception\PodcastNotFoundException;
use App\SpokenAudio\Application\Exception\SubscriptionRefusedException;
use App\SpokenAudio\Application\Port\PodcastFeedStoreInterface;
use App\SpokenAudio\Application\Service\PodcastRemoval;
use App\SpokenAudio\Domain\Repository\PodcastRepositoryInterface;
use App\SpokenAudio\Domain\ValueObject\SubscriptionRefusal;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final readonly class EndPodcastSubscriptionHandler
{
    public function __construct(
        private PodcastRepositoryInterface $podcasts,
        private PodcastFeedStoreInterface $feeds,
        private PodcastRemoval $removal,
    ) {}

    /**
     * @throws PodcastNotFoundException     for a show that has no feed, and one that the member cannot open any more
     * @throws SubscriptionRefusedException when somebody else subscribed
     */
    #[AsMessageHandler]
    public function __invoke(EndPodcastSubscriptionCommand $command): void
    {
        $show = $this->podcasts->findShowByPublicId($command->show);
        $feed = $show === null || !$command->scope->allows($show->getLibraryId()) ? null : $this->feeds->find($show->getId());
        if ($show === null || $feed === null) {
            throw PodcastNotFoundException::show($command->show);
        }
        if (!$command->isAdministrator && $feed->getState()->addedBy?->equals($command->member) !== true) {
            throw new SubscriptionRefusedException(SubscriptionRefusal::NotYours);
        }

        $this->removal->remove($show->getLibraryId(), $show->getId());
    }
}
