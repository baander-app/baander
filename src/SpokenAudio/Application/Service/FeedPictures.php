<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Service;

use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Application\Port\FeedSourceInterface;
use App\SpokenAudio\Application\Port\PodcastFeedStoreInterface;
use App\SpokenAudio\Domain\Repository\PodcastRepositoryInterface;
use Psr\Log\LoggerInterface;
use Throwable;

/** Shows a podcast with the picture that its feed names. Without one the podcast is there all the same, and the next reading tries again. */
final readonly class FeedPictures
{
    public function __construct(
        private PodcastRepositoryInterface $podcasts,
        private PodcastFeedStoreInterface $feeds,
        private FeedSourceInterface $source,
        private PodcastCovers $covers,
        private TransactionPortInterface $transaction,
        private LoggerInterface $logger,
    ) {}

    /** @param ?string $address where the feed has the picture now */
    public function refresh(Uuid $showId, #[\SensitiveParameter] ?string $address): void
    {
        $show = $this->podcasts->findShow($showId);
        if ($address === null || $show === null || $this->feeds->find($showId)?->getState()->picture === $address) {
            return;
        }
        $picture = $this->source->picture($address);
        if ($picture === null) {
            $this->logger->notice('The picture of a podcast could not be fetched.', ['show' => $show->getPublicId()->toString()]);

            return;
        }
        try {
            $this->covers->follow($show, $picture);
        } catch (Throwable $failure) {
            $this->logger->error('Failed to store the picture of a podcast.', ['show' => $show->getPublicId()->toString(), 'exception' => $failure]);

            return;
        }
        $this->transaction->run(function () use ($show, $address): void {
            $this->podcasts->lockShow($show->getLibraryId(), $show->getId());
            $feed = $this->feeds->find($show->getId());
            if ($feed !== null) {
                $feed->showsPicture($address);
                $this->feeds->save($feed);
            }
        });
    }
}
