<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Message;

/** A turn of a member's list: one podcast. */
final readonly class SubscribeFromListMessage
{
    /** @param ?string $round the token of the round that this turn belongs to; null begins one unless one runs for the member */
    public function __construct(
        public string $member,
        public ?string $round = null,
    ) {}
}
