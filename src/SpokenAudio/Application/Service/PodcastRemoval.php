<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Service;

use App\Shared\Application\Exception\LockWaitFault;
use App\Shared\Application\Exception\QueryTimeFault;
use App\Shared\Application\Exception\RetryableFault;
use App\Shared\Application\Exception\TransactionDeadlockException;
use App\Shared\Application\Service\DeletionInParts;
use App\Shared\Application\Service\DeletionTransaction;
use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Application\DTO\RemovedEpisodes;
use App\SpokenAudio\Application\Port\EpisodeFilesInterface;
use App\SpokenAudio\Application\Port\PodcastFeedStoreInterface;
use App\SpokenAudio\Domain\Repository\PodcastRepositoryInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Removes a podcast whose subscription ends, in short transactions, so that a member who listens to one of its episodes
 * waits for one of them at most. The feed goes first and by itself. From then on the podcast can be added anew beside
 * this, no reading files its episodes again, and a show of a kept library without a feed is one whose removal broke off.
 */
final readonly class PodcastRemoval
{
    private const int AT_ONCE = 20;

    public function __construct(
        private PodcastRepositoryInterface $podcasts,
        private PodcastFeedStoreInterface $feeds,
        private EpisodeFilesInterface $files,
        private PodcastCovers $covers,
        private DeletionTransaction $deletions,
        private DeletionInParts $parts,
        private LoggerInterface $logger,
    ) {}

    /**
     * Runs outside a transaction. What is left when others are in the way all the time goes with finish().
     *
     * @throws LockWaitFault|QueryTimeFault|TransactionDeadlockException when they were in the way of the feed already; nothing has changed then
     */
    public function remove(Uuid $library, Uuid $show): void
    {
        $this->deletions->beforeTitles(function () use ($library, $show): void {
            // Against a new subscription to the same podcast, and against a reading of the feed.
            $this->podcasts->lockLibrary($library);
            $this->podcasts->lockShow($library, $show);
            $this->feeds->remove($show);
        });
        $this->removeShow($library, $show);
    }

    /** Takes up what broke off, also the shows that an interrupted deletion of their library left without feeds. */
    public function finish(): void
    {
        foreach ($this->feeds->withoutFeed(self::AT_ONCE) as [$library, $show]) {
            try {
                $this->removeShow($library, $show);
            } catch (Throwable $failure) {
                $this->logger->error('The rest of a podcast without a subscription could not be removed. The next reading of the feeds tries it again.', ['show' => $show->toString(), 'exception' => $failure]);
            }
        }
    }

    /** What is gone is cleaned up after each part, because nothing finds the pictures of removed episodes again when the process is killed. */
    private function removeShow(Uuid $library, Uuid $show): void
    {
        try {
            $this->parts->run(function (int $most) use ($library, $show): bool {
                $removed = $this->deletions->ofTitles(function () use ($library, $show, $most): ?\Closure {
                    $this->podcasts->lockShow($library, $show);

                    return $this->feeds->lockSome($show, $most);
                });
                if (!$removed instanceof RemovedEpisodes) {
                    return false;
                }
                $this->files->drop($library, $removed->episodes);
                $this->covers->removeUnused(...$removed->images);

                return true;
            });
        } catch (RetryableFault|QueryTimeFault|TransactionDeadlockException $inTheWay) {
            // The subscription has ended, so nobody is told to end it again.
            $this->logger->notice('The rest of a podcast without a subscription was left to the next reading of the feeds.', ['show' => $show->toString(), 'exception' => $inTheWay]);
        }
    }
}
