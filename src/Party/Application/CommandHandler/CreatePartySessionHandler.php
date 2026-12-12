<?php

declare(strict_types=1);

namespace App\Party\Application\CommandHandler;

use App\Party\Application\Command\CreatePartySessionCommand;
use App\Party\Application\Exception\PartyRefusal;
use App\Party\Application\Exception\PartyRefusedException;
use App\Party\Application\Port\PartyInvitationPortInterface;
use App\Party\Application\Port\PartyMemberPortInterface;
use App\Party\Application\Port\PartySessionPortInterface;
use App\Party\Application\Service\HostingEligibility;
use App\Party\Application\Service\PartyLimits;
use App\Party\Application\Service\PartyTimelines;
use App\Party\Domain\Event\MemberJoined;
use App\Party\Domain\Event\PartySessionCreated;
use App\Party\Domain\Model\PartyItem;
use App\Party\Domain\Model\SyncedPartySession;
use App\Party\Domain\Repository\PartyItemRepositoryInterface;
use App\Party\Domain\ValueObject\MediaKind;
use App\Party\Domain\ValueObject\MemberRole;
use App\Party\Domain\ValueObject\PartyKind;
use App\Shared\Application\Port\TransactionPortInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Creates a watch party whose creator is its host, takes part in it and holds an invitation,
 * and whose queue begins with the video, cued as the current item.
 *
 * Parties must be switched on and the creator allowed to host. The rows are written in one
 * transaction, so a party never exists without its host's participation, invitation and first
 * item, and that transaction counts the running parties under the creations lock, so two
 * creations for the last place under the concurrent limit cannot both pass. The events leave
 * after the commit.
 */
final readonly class CreatePartySessionHandler
{
    public function __construct(
        private PartySessionPortInterface $sessionPort,
        private PartyMemberPortInterface $memberPort,
        private PartyItemRepositoryInterface $items,
        private EventDispatcherInterface $eventDispatcher,
        private PartyInvitationPortInterface $invitationPort,
        private TransactionPortInterface $transaction,
        private PartyLimits $limits,
        private HostingEligibility $hosting,
        private PartyTimelines $timelines,
    ) {
    }

    /**
     * @throws PartyRefusedException when parties are switched off, the creator may not host, or as many parties run as the server allows
     */
    #[AsMessageHandler]
    public function __invoke(CreatePartySessionCommand $command): SyncedPartySession
    {
        $this->limits->requirePartiesOn();
        if (!$this->hosting->mayHost($command->getHostUserId())) {
            throw new PartyRefusedException(PartyRefusal::MayNotHost);
        }

        $session = $this->transaction->run(fn (): SyncedPartySession => $this->create($command));

        $this->eventDispatcher->dispatch(new PartySessionCreated(
            sessionId: $session->getId(),
            hostUserId: $command->getHostUserId(),
            kind: $session->getKind(),
            maxMembers: $command->getMaxMembers(),
        ));

        $this->eventDispatcher->dispatch(new MemberJoined(
            sessionId: $session->getId(),
            userId: $command->getHostUserId(),
            role: MemberRole::Host->value,
        ));

        return $session;
    }

    private function create(CreatePartySessionCommand $command): SyncedPartySession
    {
        $this->sessionPort->lockCreations();
        if ($this->sessionPort->countRunning() >= $this->limits->concurrentLimit()) {
            throw new PartyRefusedException(PartyRefusal::ConcurrentLimit);
        }

        $host = $command->getHostUserId();
        $now = $this->timelines->now();
        $session = $this->sessionPort->createSession($host, PartyKind::WatchParty, $command->getMaxMembers());

        // The item refers to the stored party, and the party then to the stored item.
        $item = PartyItem::queue($session, MediaKind::Video, $command->getVideoId(), $host, position: 0);
        $this->items->save($item);
        $session->cue($item, $now);

        $participant = $this->memberPort->join($host, $session->getId(), $now);
        $this->timelines->schedule($session, [$participant], [$item]);
        $this->sessionPort->save($session);

        // No row lock is taken: the party is not committed yet, so no other change of its
        // invitations can run beside this one.
        $this->invitationPort->invite($host, $session->getId());

        return $session;
    }
}
