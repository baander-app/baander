<?php

declare(strict_types=1);

namespace App\Party\Application\CommandHandler;

use App\Party\Application\Command\TransferHostCommand;
use App\Party\Application\Exception\PartyNotFoundException;
use App\Party\Application\Exception\PartyRefusal;
use App\Party\Application\Exception\PartyRefusedException;
use App\Party\Application\Port\PartyPublicIdentityPortInterface;
use App\Party\Application\Service\HostingEligibility;
use App\Party\Application\Service\PartyTimelines;
use App\Party\Domain\Service\PartyTimeline;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Application\Exception\NotFoundException;
use DateTimeImmutable;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Hands the host role of a running party to another live member who is present and may host.
 *
 * The transfer is a turn on the party: it decides on the host and the members as they are stored
 * once its turn comes, the revision advances and the room hears the new host. The target is
 * resolved only after the caller is known to be the host, so a caller who is not learns nothing
 * about which users exist. An away target is refused, because the turn's closing settle would
 * pass the role from an away host straight on to the earliest-joined present member who may host.
 */
final readonly class TransferHostHandler
{
    public function __construct(
        private PartyTimelines $timelines,
        private PartyPublicIdentityPortInterface $identities,
        private HostingEligibility $hosting,
    ) {
    }

    /**
     * @throws PartyNotFoundException when the party does not exist
     * @throws AccessDeniedException  when the caller is not the party's host
     * @throws NotFoundException      when no user has the target's public ID
     * @throws InvalidInputException  when the target is the host already, takes no live part in the party or is away
     * @throws PartyRefusedException  when the party has ended, or the target may not host
     */
    #[AsMessageHandler]
    public function __invoke(TransferHostCommand $command): void
    {
        $this->timelines->take(
            $command->getSessionId(),
            fn (PartyTimeline $timeline, DateTimeImmutable $now): null => $this->transfer($timeline, $command, $now),
        );
    }

    private function transfer(PartyTimeline $timeline, TransferHostCommand $command, DateTimeImmutable $now): null
    {
        $session = $timeline->session();
        $hostUserId = $command->getCurrentHostUserId();
        if (!$session->isHostedBy($hostUserId)) {
            throw new AccessDeniedException('Only the host may transfer the party.');
        }

        $newHostUserId = $this->identities->userId($command->getNewHostPublicId());
        if ($newHostUserId->equals($hostUserId)) {
            throw new InvalidInputException('The new host already hosts the party.');
        }
        if (!$session->isActive()) {
            throw new PartyRefusedException(PartyRefusal::Ended);
        }
        $newHost = $timeline->member($newHostUserId);
        if ($newHost === null || !$newHost->isLive()) {
            throw new InvalidInputException('The new host is not a party member.');
        }
        if (!$this->hosting->mayHost($newHostUserId)) {
            throw new PartyRefusedException(PartyRefusal::MayNotHost, message: 'The new host may not host parties. Choose another member.');
        }
        if (!$newHost->canHostAt($now)) {
            throw new InvalidInputException('The new host is away. Hand the party over once they are back.');
        }

        $session->transferHost($newHostUserId);

        return null;
    }
}
