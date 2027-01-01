<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\CommandHandler;

use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Application\Command\BringPodcastListCommand;
use App\SpokenAudio\Application\DTO\BroughtList;
use App\SpokenAudio\Application\DTO\BroughtPodcast;
use App\SpokenAudio\Application\DTO\ListedPodcast;
use App\SpokenAudio\Application\Exception\PodcastNotFoundException;
use App\SpokenAudio\Application\Exception\SubscriptionRefusedException;
use App\SpokenAudio\Application\Message\SubscribeFromListMessage;
use App\SpokenAudio\Application\Port\AwaitedSubscriptionsInterface;
use App\SpokenAudio\Application\Port\ListeningPositionStoreInterface;
use App\SpokenAudio\Application\Port\PodcastFeedStoreInterface;
use App\SpokenAudio\Application\Port\PodcastListFormatInterface;
use App\SpokenAudio\Application\Port\SubscriptionsInterface;
use App\SpokenAudio\Application\Service\SubscriptionPermission;
use App\SpokenAudio\Domain\Repository\PodcastRepositoryInterface;
use App\SpokenAudio\Domain\ValueObject\FeedAddress;
use App\SpokenAudio\Domain\ValueObject\SubscriptionRefusal;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/** Keeps what of a list is missing in the library. A worker subscribes to it. */
final readonly class BringPodcastListHandler
{
    /** Of all lists of an account together. */
    private const int MOST_AWAITED = 1000;

    public function __construct(
        private SubscriptionPermission $permission,
        private SubscriptionsInterface $subscriptions,
        private PodcastListFormatInterface $format,
        private PodcastRepositoryInterface $podcasts,
        private PodcastFeedStoreInterface $feeds,
        private AwaitedSubscriptionsInterface $awaited,
        private ListeningPositionStoreInterface $members,
        private TransactionPortInterface $transaction,
        private MessageBusInterface $bus,
        private ClockInterface $clock,
    ) {}

    /**
     * @throws SubscriptionRefusedException
     * @throws PodcastNotFoundException     when the member has no such library
     */
    #[AsMessageHandler]
    public function __invoke(BringPodcastListCommand $command): BroughtList
    {
        $refusal = $this->permission->refusal($command->member);
        if ($refusal !== null) {
            throw new SubscriptionRefusedException($refusal);
        }
        $library = $this->subscriptions->findLibrary($command->library, $command->scope) ?? throw PodcastNotFoundException::library($command->library);
        if (!$library->isKept) {
            throw new SubscriptionRefusedException(SubscriptionRefusal::NotKept);
        }
        $listed = array_map(static fn (ListedPodcast $listed): BroughtPodcast => BroughtPodcast::of($listed), $this->format->read($command->file));
        // The first of several entries with one address counts.
        $podcasts = array_column(array_reverse($listed), null, 'digest') |> array_reverse(...);
        $brought = $this->transaction->run(fn (): BroughtList => $this->keep($command->member, $library->id, $podcasts));
        if ($brought->added > 0) {
            $this->bus->dispatch(new SubscribeFromListMessage($command->member->toString()));
        }

        return $brought;
    }

    /** @param array<string, BroughtPodcast> $podcasts by digest */
    private function keep(Uuid $member, Uuid $library, array $podcasts): BroughtList
    {
        // The library before the member, whose sign-in would wait as long as this does.
        $this->podcasts->lockLibrary($library);
        if (!$this->members->holdMember($member)) {
            throw new NotFoundException('The member no longer exists.');
        }
        $this->feeds->holdSubscriptions($member);
        $digests = array_map(strval(...), array_keys($podcasts));
        $known = $this->awaited->known($library, $digests);
        $missing = array_diff_key($podcasts, array_flip($known));
        if ($missing !== [] && $this->awaited->countBeside($member, $library, $digests) + count($missing) > self::MOST_AWAITED) {
            throw new SubscriptionRefusedException(SubscriptionRefusal::TooManyAwaited);
        }
        $this->awaited->drop($member, $library, $known);
        $this->awaited->add($member, $library, array_values($missing), $this->clock->now());

        return new BroughtList(
            found: count($podcasts),
            known: count($known),
            added: count(array_filter($missing, static fn (BroughtPodcast $podcast): bool => $podcast->address instanceof FeedAddress)),
        );
    }
}
