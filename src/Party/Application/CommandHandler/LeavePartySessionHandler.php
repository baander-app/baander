<?php

declare(strict_types=1);

namespace App\Party\Application\CommandHandler;

use App\Party\Application\Command\LeavePartySessionCommand;
use App\Party\Application\Exception\PartyNotFoundException;
use App\Party\Application\Service\PartyTimelines;
use App\Party\Domain\Service\PartyTimeline;
use App\Party\Domain\ValueObject\LeaveReason;
use DateTimeImmutable;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Takes a member out of a party; their participation stays as the record that they took part.
 * The leave is a turn on the party timeline, so the timeline's rules decide what follows: when
 * the host leaves, the earliest-joined present member who may host takes the role; with none,
 * a playing party plays out its item and any other ends; when nobody remains, the party ends.
 *
 * The leave runs under the party's row lock, so it decides on the host and the members as they
 * are stored once its turn comes. A user who is not a member changes nothing. The events leave
 * after the commit: the live room drops the member's sockets on MemberLeft, and dropped before
 * the leave is visible, a socket joining meanwhile would stay in the room.
 */
final readonly class LeavePartySessionHandler
{
    public function __construct(
        private PartyTimelines $timelines,
    ) {
    }

    #[AsMessageHandler]
    public function __invoke(LeavePartySessionCommand $command): void
    {
        try {
            $this->timelines->take(
                $command->getSessionId(),
                static fn (PartyTimeline $timeline, DateTimeImmutable $now): bool => $timeline->leave($command->getUserId(), LeaveReason::Left, $now),
            );
        } catch (PartyNotFoundException) {
            // A party that does not exist has no member to take out.
        }
    }
}
