<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\CommandHandler;

use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Application\Command\SubscribeToPodcastCommand;
use App\SpokenAudio\Application\DTO\FetchedFeed;
use App\SpokenAudio\Application\DTO\Subscribed;
use App\SpokenAudio\Application\Exception\FeedRefusedException;
use App\SpokenAudio\Application\Exception\PodcastNotFoundException;
use App\SpokenAudio\Application\Exception\SubscriptionRefusedException;
use App\SpokenAudio\Application\Message\FetchEpisodesMessage;
use App\SpokenAudio\Application\Message\ReadPodcastFeedMessage;
use App\SpokenAudio\Application\Port\FeedSourceInterface;
use App\SpokenAudio\Application\Port\ListeningPositionStoreInterface;
use App\SpokenAudio\Application\Port\PodcastFeedStoreInterface;
use App\SpokenAudio\Application\Port\SubscriptionsInterface;
use App\SpokenAudio\Application\Service\FeedFiling;
use App\SpokenAudio\Application\Service\FeedPictures;
use App\SpokenAudio\Application\Service\SubscriptionPermission;
use App\SpokenAudio\Application\Settings\SpokenAudioSettingDefinitions;
use App\SpokenAudio\Domain\Model\PodcastFeed;
use App\SpokenAudio\Domain\Model\PodcastShow;
use App\SpokenAudio\Domain\Repository\PodcastRepositoryInterface;
use App\SpokenAudio\Domain\ValueObject\FeedAddress;
use App\SpokenAudio\Domain\ValueObject\FeedRefusal;
use App\SpokenAudio\Domain\ValueObject\SubscriptionRefusal;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/** The member waits for it, so the feed is read here, its newest episodes are filed, and a worker files the others. */
final readonly class SubscribeToPodcastHandler
{
    /** The episodes that are filed while the member waits. */
    private const int AT_FIRST = 200;

    public function __construct(
        private SubscriptionPermission $permission,
        private SubscriptionsInterface $subscriptions,
        private FeedSourceInterface $source,
        private PodcastRepositoryInterface $podcasts,
        private PodcastFeedStoreInterface $feeds,
        private FeedFiling $filing,
        private FeedPictures $pictures,
        private ListeningPositionStoreInterface $members,
        private SystemSettingsPortInterface $settings,
        private TransactionPortInterface $transaction,
        private MessageBusInterface $bus,
        private ClockInterface $clock,
    ) {}

    /**
     * @throws SubscriptionRefusedException
     * @throws PodcastNotFoundException when the member has no such library
     */
    #[AsMessageHandler]
    public function __invoke(SubscribeToPodcastCommand $command): Subscribed
    {
        $refusal = $this->permission->refusal($command->member);
        if ($refusal !== null) {
            throw new SubscriptionRefusedException($refusal);
        }
        $library = $this->subscriptions->findLibrary($command->library, $command->scope) ?? throw PodcastNotFoundException::library($command->library);
        if (!$library->isKept) {
            throw new SubscriptionRefusedException(SubscriptionRefusal::NotKept);
        }
        $typed = FeedAddress::fromText($command->address);
        if ($typed instanceof FeedRefusal) {
            throw new SubscriptionRefusedException($typed);
        }
        $known = $this->showOf($library->id, $typed);
        if ($known !== null) {
            return new Subscribed($known->getPublicId(), isNew: false);
        }
        try {
            $fetched = $this->source->find($typed);
        } catch (FeedRefusedException $refused) {
            throw new SubscriptionRefusedException($refused->reason);
        }

        return $this->subscribe($command->member, $library->id, $typed, $fetched);
    }

    private function subscribe(Uuid $member, Uuid $library, FeedAddress $typed, FetchedFeed $fetched): Subscribed
    {
        $isComplete = $fetched->read->count <= self::AT_FIRST;
        $hasFiles = false;
        $show = PodcastShow::create($library, null, FeedFiling::showFacts($fetched->read->facts->show, $fetched->addresses, $fetched->address->url));
        $feed = PodcastFeed::create($show->getId(), $library, $fetched->address, $member, $this->clock->now());
        $portions = iterator_to_array($this->filing->portions($feed, $fetched->read, $fetched->addresses, [], self::AT_FIRST), false);
        $known = $this->transaction->run(function () use ($member, $library, $typed, $fetched, $show, $feed, $portions, $isComplete, &$hasFiles): ?PodcastShow {
            // The library before the member, whose sign-in would wait as long as this does.
            $this->podcasts->lockLibrary($library);
            if (!$this->members->holdMember($member)) {
                throw new NotFoundException('The member no longer exists.');
            }
            $this->feeds->holdSubscriptions($member);
            $known = $this->showOf($library, $fetched->address) ?? $this->showOf($library, $typed);
            if ($known !== null) {
                return $known;
            }
            if ($this->feeds->countOf($member) >= $this->settings->get(SpokenAudioSettingDefinitions::MAX_SUBSCRIPTIONS)) {
                throw new SubscriptionRefusedException(SubscriptionRefusal::TooMany);
            }
            $now = $this->clock->now();
            $this->podcasts->addShow($show);
            $this->feeds->add($feed);
            $this->filing->describe($show, $feed, $fetched->read, $fetched->addresses);
            foreach ($portions as $portion) {
                $this->feeds->file($feed, $portion, $now);
            }
            if ($isComplete) {
                $feed->wasRead($now, $fetched->etag, $fetched->modified, $this->feeds->newest($show->getId()));
                $this->feeds->save($feed);
            }
            $hasFiles = $this->feeds->askForNewest($show->getId(), $this->settings->get(SpokenAudioSettingDefinitions::AHEAD), $now);

            return null;
        });
        if ($known !== null) {
            return new Subscribed($known->getPublicId(), isNew: false);
        }
        $this->pictures->refresh($show->getId(), $fetched->read->facts->picture);
        if (!$isComplete) {
            $this->bus->dispatch(new ReadPodcastFeedMessage($show->getId()->toString()));
        }
        if ($hasFiles) {
            $this->bus->dispatch(new FetchEpisodesMessage());
        }

        return new Subscribed($show->getPublicId(), isNew: true);
    }

    private function showOf(Uuid $library, FeedAddress $address): ?PodcastShow
    {
        $feed = $this->feeds->findByAddress($library, $address);

        return $feed === null ? null : $this->podcasts->findShow($feed->getShowId());
    }
}
