<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Query;

use App\SpokenAudio\Domain\ValueObject\FeedRefusal;
use App\SpokenAudio\Domain\ValueObject\SubscriptionRefusal;

/** A podcast of a list that could not be added. */
final readonly class RefusedPodcast
{
    /** @param ?string $address null for one that the server does not ask, which can hold a password */
    public function __construct(
        public string $name,
        #[\SensitiveParameter]
        public ?string $address,
        public FeedRefusal|SubscriptionRefusal $reason,
    ) {}
}
