<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Query;

use DateTimeImmutable;

/** What a member learns of the feed of a show, which is not its address. */
final readonly class FollowedFeed
{
    /**
     * @param bool               $isOwn           whether the member subscribed, and so can end it
     * @param ?DateTimeImmutable $unansweredSince null also in the first day, because a publisher's server can be away for an hour
     */
    public function __construct(
        public bool $isOwn,
        public ?DateTimeImmutable $unansweredSince,
    ) {}
}
