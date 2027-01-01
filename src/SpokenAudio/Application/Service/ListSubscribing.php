<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Service;

use App\Library\Application\Port\LibraryReadScopeProviderInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Application\Command\SubscribeToPodcastCommand;
use App\SpokenAudio\Application\DTO\AwaitedSubscription;
use App\SpokenAudio\Application\Exception\PodcastNotFoundException;
use App\SpokenAudio\Application\Exception\SubscriptionRefusedException;
use App\SpokenAudio\Application\Port\AwaitedSubscriptionsInterface;
use App\SpokenAudio\Application\Port\ListeningPositionStoreInterface;
use App\SpokenAudio\Application\Port\PodcastFeedStoreInterface;
use App\SpokenAudio\Domain\ValueObject\FeedRefusal;
use App\SpokenAudio\Domain\ValueObject\SubscriptionRefusal;
use Closure;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;

/** Subscribes to the podcasts of a member's lists, each as if the member had entered its address now. */
final readonly class ListSubscribing
{
    public function __construct(
        private AwaitedSubscriptionsInterface $awaited,
        private ListeningPositionStoreInterface $members,
        private PodcastFeedStoreInterface $feeds,
        private LibraryReadScopeProviderInterface $scopes,
        private TransactionPortInterface $transaction,
        private MessageBusInterface $bus,
        private ClockInterface $clock,
    ) {}

    /**
     * Ends the try of one podcast. What ends the work in another way has been counted as a try before.
     *
     * @return bool false when none was due
     */
    public function turn(Uuid $member): bool
    {
        $awaited = $this->write($member, fn (): ?AwaitedSubscription => $this->awaited->take($member, $this->clock->now()));
        if (!$awaited instanceof AwaitedSubscription) {
            return false;
        }
        // Outside of a transaction, because it waits for the publisher.
        $refusal = $this->subscribe($member, $awaited);
        $this->write($member, function () use ($member, $awaited, $refusal): void {
            match (true) {
                $refusal === null => $this->awaited->end($awaited),
                // It comes again until its tries are used up.
                $refusal === FeedRefusal::NoAnswer && $awaited->tries < AwaitedSubscriptionsInterface::MOST_TRIES => null,
                $refusal instanceof FeedRefusal => $this->awaited->refuse($awaited, $refusal),
                // The publishers of the others need not be asked.
                in_array($refusal, [SubscriptionRefusal::NotKept, SubscriptionRefusal::LibraryNotOpen], true) => $this->awaited->refuseWaiting($member, $awaited->library, $refusal),
                default => $this->awaited->refuseWaiting($member, null, $refusal),
            };
        });

        return true;
    }

    public function isDue(Uuid $member): bool
    {
        return $this->awaited->isDue($member, $this->clock->now());
    }

    private function subscribe(Uuid $member, AwaitedSubscription $awaited): FeedRefusal|SubscriptionRefusal|null
    {
        try {
            $this->bus->dispatch(new SubscribeToPodcastCommand($member, $this->scopes->forUser($member), $awaited->libraryPublicId, $awaited->address->url));

            return null;
        } catch (HandlerFailedException $failure) {
            $cause = $failure->getPrevious();

            return match (true) {
                $cause instanceof SubscriptionRefusedException => $cause->reason,
                $cause instanceof PodcastNotFoundException => SubscriptionRefusal::LibraryNotOpen,
                default => throw $failure,
            };
        }
    }

    /** @param Closure(): mixed $change */
    private function write(Uuid $member, Closure $change): mixed
    {
        return $this->transaction->run(function () use ($member, $change): mixed {
            if (!$this->members->holdMember($member)) {
                return null;
            }
            $this->feeds->holdSubscriptions($member);

            return $change();
        });
    }
}
