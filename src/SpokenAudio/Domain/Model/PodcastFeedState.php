<?php

declare(strict_types=1);

namespace App\SpokenAudio\Domain\Model;

use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Domain\ValueObject\FeedAddress;
use App\SpokenAudio\Domain\ValueObject\FeedRefusal;
use DateTimeImmutable;

/** Changed by the feed and read by its store alone. */
final class PodcastFeedState
{
    public function __construct(
        public readonly Uuid $showId,
        public readonly Uuid $libraryId,
        public FeedAddress $address,
        /** Null once the account is gone. */
        public readonly ?Uuid $addedBy,
        public readonly DateTimeImmutable $createdAt,
        /** Null for a feed that is asked no more. */
        public ?DateTimeImmutable $nextReadAt,
        /** When it answered last. */
        public ?DateTimeImmutable $readAt = null,
        public ?string $etag = null,
        public ?string $modified = null,
        /** The address of the show's picture, which is fetched again when it changes. */
        public ?string $picture = null,
        public int $failures = 0,
        public ?DateTimeImmutable $failingSince = null,
        public ?FeedRefusal $failure = null,
    ) {}
}
