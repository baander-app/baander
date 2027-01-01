<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Service;

use App\Shared\Application\Exception\TransactionDeadlockException;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Application\Service\RepeatedTransaction;
use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Application\DTO\FetchedFeed;
use App\SpokenAudio\Application\DTO\ShowBeforeFiling;
use App\SpokenAudio\Application\Exception\FeedRefusedException;
use App\SpokenAudio\Application\Port\FeedSourceInterface;
use App\SpokenAudio\Application\Port\PodcastFeedStoreInterface;
use App\SpokenAudio\Application\Settings\SpokenAudioSettingDefinitions;
use App\SpokenAudio\Domain\Model\PodcastFeed;
use App\SpokenAudio\Domain\Model\PodcastShow;
use App\SpokenAudio\Domain\Repository\PodcastRepositoryInterface;
use App\SpokenAudio\Domain\ValueObject\FeedAddress;
use App\SpokenAudio\Domain\ValueObject\FeedRefusal;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/** Reads the feed of a show again and files what is new in it. */
final readonly class FeedReading
{
    public function __construct(
        private PodcastRepositoryInterface $podcasts,
        private PodcastFeedStoreInterface $feeds,
        private FeedSourceInterface $source,
        private FeedFiling $filing,
        private FeedPictures $pictures,
        private EpisodeNews $news,
        private SystemSettingsPortInterface $settings,
        private TransactionPortInterface $transaction,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {}

    /** @return bool whether there is a file to fetch now */
    public function read(Uuid $show): bool
    {
        $feed = $this->feeds->find($show);
        if ($feed === null || !$feed->isDue($this->clock->now())) {
            return false;
        }
        try {
            $fetched = $this->source->readAgain($feed);
        } catch (FeedRefusedException $refused) {
            $this->recordFailure($feed, $refused->reason);

            return false;
        }
        try {
            $hasFiles = $fetched !== null && $this->file($feed, $fetched);
            if ($fetched === null) {
                $this->change($feed, fn (PodcastFeed $current) => $current->hasAnswered($this->clock->now(), $this->feeds->newest($show)));
            }
        } catch (TransactionDeadlockException $deadlock) {
            throw $deadlock;
        } catch (Throwable $failure) {
            // A feed that breaks the filing would otherwise be fetched again and again.
            $this->recordFailure($this->feeds->find($show) ?? $feed, FeedRefusal::NoPodcast);

            throw $failure;
        }
        $this->pictures->refresh($show, $fetched?->read->facts->picture);

        return $hasFiles;
    }

    /**
     * Files a feed in transactions that each hold the show for moments. The newest of the new episodes come last, together
     * with the news of them and the end of the reading. So a reading that breaks off leaves that news to the next one.
     *
     * @return bool whether there is a file to fetch now
     */
    private function file(PodcastFeed $feed, FetchedFeed $fetched): bool
    {
        $addresses = [$feed->getAddress()->url, ...$fetched->addresses];
        $this->follow($feed, $fetched->address);
        /** @var ?ShowBeforeFiling $before */
        $before = null;
        $feed = $this->change($feed, function (PodcastFeed $current, PodcastShow $show) use ($fetched, $addresses, &$before): void {
            // A worker files the older episodes of a new show in the first reading.
            $before = $current->getState()->readAt === null ? null : $this->news->before($show->getId());
            $this->filing->describe($show, $current, $fetched->read, $addresses);
            $current->isBeingFiled($this->clock->now());
        });
        if ($feed === null) {
            return false;
        }
        // One time for all portions: episodes without a date of their own stand in the order of the feed.
        $now = $this->clock->now();
        $newest = [];
        $hasFiles = false;
        try {
            foreach ($this->filing->portions($feed, $fetched->read, $addresses, $this->feeds->episodes($feed->getShowId())) as $portion) {
                foreach ($portion as $place => $entry) {
                    if ($before?->isNews($entry) === true && count($newest) < FeedFiling::AT_ONCE) {
                        $newest[] = $entry;
                        unset($portion[$place]);
                    }
                }
                $filed = $portion === [] ? $feed : $this->change($feed, function (PodcastFeed $current) use ($portion, $now): void {
                    $this->feeds->file($current, array_values($portion), $now);
                    $current->isBeingFiled($this->clock->now());
                });
                if ($filed === null) {
                    return false;
                }
                $feed = $filed;
            }
            $this->change($feed, function (PodcastFeed $current, PodcastShow $show) use ($fetched, $newest, $before, $now, &$hasFiles): void {
                $this->feeds->file($current, $newest, $now);
                $this->news->tell($show, $before);
                $current->wasRead($now, $fetched->etag, $fetched->modified, $this->feeds->newest($show->getId()));
                $hasFiles = $this->feeds->askForNewest($show->getId(), $this->settings->get(SpokenAudioSettingDefinitions::AHEAD), $now);
            });
        } catch (TransactionDeadlockException $deadlock) {
            // The message comes again, and has to find the feed due.
            $this->change($feed, fn (PodcastFeed $current) => $current->isLeftToTheNextReading($this->clock->now()));

            throw $deadlock;
        }
        $this->trim($feed);

        return $hasFiles;
    }

    /** Somebody who begins to listen to an old episode waits while it is removed, so a transaction removes only some. */
    private function trim(PodcastFeed $feed): void
    {
        try {
            do {
                $isWithinLimit = RepeatedTransaction::run($this->transaction, function () use ($feed): bool {
                    $this->podcasts->lockShow($feed->getLibraryId(), $feed->getShowId());

                    return $this->filing->trim($feed->getShowId());
                });
            } while (!$isWithinLimit);
        } catch (TransactionDeadlockException $deadlock) {
            $this->logger->notice('The old episodes of a podcast were left to the next reading.', ['show' => $feed->getShowId()->toString(), 'exception' => $deadlock]);
        }
    }

    /** Reads the feed at its new address from now on. */
    private function follow(PodcastFeed $feed, FeedAddress $address): void
    {
        if ($address->digest() === $feed->getAddress()->digest()) {
            return;
        }
        $this->transaction->run(function () use ($feed, $address): void {
            // Two shows of a library do not have one address, and so no other show is added or moved meanwhile.
            $this->podcasts->lockLibrary($feed->getLibraryId());
            $this->podcasts->lockShow($feed->getLibraryId(), $feed->getShowId());
            $current = $this->current($feed);
            if ($current === null) {
                return;
            }
            if ($this->feeds->findByAddress($feed->getLibraryId(), $address) === null) {
                $current->moveTo($address);
                $this->feeds->save($current);
            } else {
                $this->logger->warning('A podcast moved to an address that another show of its library has.', ['show' => $feed->getShowId()->toString()]);
            }
        });
    }

    private function recordFailure(PodcastFeed $feed, FeedRefusal $reason): void
    {
        $this->logger->notice('The feed of a podcast could not be read.', ['show' => $feed->getShowId()->toString(), 'reason' => $reason->value]);
        $this->change($feed, fn (PodcastFeed $current) => $current->hasFailed($this->clock->now(), $reason));
    }

    /**
     * Changes the show and its feed as they are now, in one transaction.
     *
     * @param \Closure(PodcastFeed, PodcastShow): mixed $change
     *
     * @return ?PodcastFeed as it is then; null when another reading was faster or the subscription has ended
     */
    private function change(PodcastFeed $read, \Closure $change): ?PodcastFeed
    {
        return RepeatedTransaction::run($this->transaction, function () use ($read, $change): ?PodcastFeed {
            $this->podcasts->lockShow($read->getLibraryId(), $read->getShowId());
            $current = $this->current($read);
            $show = $this->podcasts->findShow($read->getShowId());
            if ($current === null || $show === null) {
                return null;
            }
            $stored = clone $current->getState();
            $change($current, $show);
            if ($current->getState() != $stored) {
                $this->feeds->save($current);
            }

            return $current;
        });
    }

    private function current(PodcastFeed $read): ?PodcastFeed
    {
        $current = $this->feeds->find($read->getShowId());

        return $current?->getState()->nextReadAt == $read->getState()->nextReadAt ? $current : null;
    }
}
