<?php

declare(strict_types=1);

namespace App\Party\Application\CommandHandler;

use App\Party\Application\Command\DeclinePartyInvitationCommand;
use App\Party\Application\Exception\PartyNotFoundException;
use App\Party\Application\Service\PartyGuestList;
use App\Party\Application\Service\PartyTimelines;
use App\Party\Domain\Service\PartyTimeline;
use DateTimeImmutable;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The invited user declines their invitation to a running party they take no live part in; for
 * anyone else nothing changes. The invitation stays, so they may still join from the link.
 *
 * The decline is a turn on the party, so it is ordered with a join from the user's other device
 * and with the host's invites and revokes.
 */
final readonly class DeclinePartyInvitationHandler
{
    public function __construct(
        private PartyTimelines $timelines,
        private PartyGuestList $guestList,
    ) {
    }

    /** @throws PartyNotFoundException when the party does not exist */
    #[AsMessageHandler]
    public function __invoke(DeclinePartyInvitationCommand $command): void
    {
        $this->timelines->take(
            $command->sessionId,
            function (PartyTimeline $timeline, DateTimeImmutable $now) use ($command): void {
                $this->guestList->declineInvitation($timeline, $command->userId, $now);
            },
        );
    }
}
