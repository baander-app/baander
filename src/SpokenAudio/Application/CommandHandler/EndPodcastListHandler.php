<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\CommandHandler;

use App\Shared\Application\Port\TransactionPortInterface;
use App\SpokenAudio\Application\Command\EndPodcastListCommand;
use App\SpokenAudio\Application\Port\AwaitedSubscriptionsInterface;
use App\SpokenAudio\Application\Port\ListeningPositionStoreInterface;
use App\SpokenAudio\Application\Port\PodcastFeedStoreInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final readonly class EndPodcastListHandler
{
    public function __construct(
        private AwaitedSubscriptionsInterface $awaited,
        private ListeningPositionStoreInterface $members,
        private PodcastFeedStoreInterface $feeds,
        private TransactionPortInterface $transaction,
    ) {}

    /** A podcast that the server asks for in this moment is still added. */
    #[AsMessageHandler]
    public function __invoke(EndPodcastListCommand $command): void
    {
        $this->transaction->run(function () use ($command): void {
            if ($this->members->holdMember($command->member)) {
                $this->feeds->holdSubscriptions($command->member);
                $this->awaited->remove($command->member, $command->part);
            }
        });
    }
}
