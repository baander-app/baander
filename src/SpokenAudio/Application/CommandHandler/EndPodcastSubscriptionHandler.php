<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\CommandHandler;

use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Application\Port\TransactionPortInterface;
use App\SpokenAudio\Application\Command\EndPodcastSubscriptionCommand;
use App\SpokenAudio\Application\DTO\RemovedShow;
use App\SpokenAudio\Application\Exception\PodcastNotFoundException;
use App\SpokenAudio\Application\Exception\SubscriptionRefusedException;
use App\SpokenAudio\Application\Port\EpisodeFilesInterface;
use App\SpokenAudio\Application\Port\ListeningPositionStoreInterface;
use App\SpokenAudio\Application\Port\PodcastFeedStoreInterface;
use App\SpokenAudio\Application\Service\PodcastCovers;
use App\SpokenAudio\Domain\Repository\PodcastRepositoryInterface;
use App\SpokenAudio\Domain\ValueObject\SubscriptionRefusal;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final readonly class EndPodcastSubscriptionHandler
{
    public function __construct(
        private PodcastRepositoryInterface $podcasts,
        private PodcastFeedStoreInterface $feeds,
        private ListeningPositionStoreInterface $members,
        private EpisodeFilesInterface $files,
        private PodcastCovers $covers,
        private TransactionPortInterface $transaction,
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
        $removed = $this->transaction->run(function () use ($command, $show): RemovedShow {
            // The library before the member, whose sign-in would wait as long as this does.
            $this->podcasts->lockLibrary($show->getLibraryId());
            if (!$this->members->holdMember($command->member)) {
                throw new NotFoundException('The member no longer exists.');
            }

            return $this->feeds->remove($show->getId());
        });
        $this->files->drop($show->getLibraryId(), $removed->episodes);
        $this->covers->removeUnused(...$removed->images);
    }
}
