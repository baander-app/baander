<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Query;

use App\SpokenAudio\Domain\ValueObject\FeedRefusal;
use DateTimeImmutable;

/** The feed of a show, for the one who subscribed and for administrators. */
final readonly class Subscription
{
    /**
     * @param ?DateTimeImmutable $readAt     when it answered last
     * @param ?DateTimeImmutable $nextReadAt null for one that is asked no more
     */
    public function __construct(
        public string $showPublicId,
        public string $title,
        public string $libraryPublicId,
        #[\SensitiveParameter]
        public string $address,
        public ?DateTimeImmutable $readAt,
        public ?DateTimeImmutable $nextReadAt,
        public ?DateTimeImmutable $failingSince,
        public ?FeedRefusal $failure,
    ) {}
}
