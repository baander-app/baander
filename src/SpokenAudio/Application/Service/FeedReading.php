<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Service;

use App\Shared\Application\Exception\TransactionDeadlockException;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Application\DTO\FetchedFeed;
use App\SpokenAudio\Application\Exception\FeedRefusedException;
use App\SpokenAudio\Application\Port\FeedSourceInterface;
use App\SpokenAudio\Application\Port\PodcastFeedStoreInterface;
use App\SpokenAudio\Application\Settings\SpokenAudioSettingDefinitions;
use App\SpokenAudio\Domain\Model\PodcastFeed;
use App\SpokenAudio\Domain\Repository\PodcastRepositoryInterface;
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
            $hasFiles = $this->write($feed, fn (PodcastFeed $current): bool => $this->file($current, $fetched));
        } catch (TransactionDeadlockException $deadlock) {
            throw $deadlock;
        } catch (Throwable $failure) {
            // A feed that breaks the filing would otherwise stay due, and be fetched again at each run.
            $this->recordFailure($feed, FeedRefusal::NoPodcast);

            throw $failure;
        }
        $this->pictures->refresh($show, $fetched?->read->facts->picture);

        return $hasFiles;
    }

    private function file(PodcastFeed $feed, ?FetchedFeed $fetched): bool
    {
        $now = $this->clock->now();
        $show = $this->podcasts->findShow($feed->getShowId());
        if ($fetched === null || $show === null) {
            $feed->hasAnswered($now, $this->feeds->newest($feed->getShowId()));

            return false;
        }
        $former = $feed->getAddress();
        if ($fetched->address->digest() !== $former->digest()) {
            if ($this->feeds->findByAddress($feed->getLibraryId(), $fetched->address) === null) {
                $feed->moveTo($fetched->address);
            } else {
                $this->logger->warning('A podcast moved to an address that another show of its library has.', ['show' => $show->getPublicId()->toString()]);
            }
        }
        // A worker files the older episodes of a new show in the first reading.
        $before = $feed->getState()->readAt === null ? null : $this->news->before($show->getId());
        $this->filing->file($show, $feed, $fetched->read, [$former->url, ...$fetched->addresses]);
        $this->news->tell($show, $before);
        $feed->wasRead($now, $fetched->etag, $fetched->modified, $this->feeds->newest($show->getId()));

        return $this->feeds->askForNewest($show->getId(), $this->settings->get(SpokenAudioSettingDefinitions::AHEAD), $now);
    }

    private function recordFailure(PodcastFeed $feed, FeedRefusal $reason): void
    {
        $this->logger->notice('The feed of a podcast could not be read.', ['show' => $feed->getShowId()->toString(), 'reason' => $reason->value]);
        $this->write($feed, function (PodcastFeed $current) use ($reason): bool {
            $current->hasFailed($this->clock->now(), $reason);

            return false;
        });
    }

    /**
     * Changes the feed as it is now, unless another reading was faster or the subscription has ended.
     *
     * @param \Closure(PodcastFeed): bool $change
     */
    private function write(PodcastFeed $read, \Closure $change): bool
    {
        return $this->transaction->run(function () use ($read, $change): bool {
            $this->podcasts->lockLibrary($read->getLibraryId());
            $current = $this->feeds->find($read->getShowId());
            if ($current === null || $current->getState()->nextReadAt != $read->getState()->nextReadAt) {
                return false;
            }
            $result = $change($current);
            $this->feeds->save($current);

            return $result;
        });
    }
}
