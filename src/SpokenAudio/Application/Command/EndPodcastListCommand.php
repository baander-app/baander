<?php

declare(strict_types=1);

namespace App\SpokenAudio\Application\Command;

use App\Shared\Domain\Model\Uuid;
use App\SpokenAudio\Domain\ValueObject\AwaitedState;

/** Stops what is still to come of a member's lists, or removes the note about what could not be added. */
final readonly class EndPodcastListCommand
{
    private function __construct(
        public Uuid $member,
        public AwaitedState $part,
    ) {}

    public static function stop(Uuid $member): self
    {
        return new self($member, AwaitedState::Waiting);
    }

    public static function removeNote(Uuid $member): self
    {
        return new self($member, AwaitedState::Refused);
    }
}
