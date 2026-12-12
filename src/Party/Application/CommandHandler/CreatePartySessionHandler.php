<?php

declare(strict_types=1);

namespace App\Party\Application\CommandHandler;

use App\Party\Application\Command\CreatePartySessionCommand;
use App\Party\Application\Port\PartyInvitationPortInterface;
use App\Party\Application\Port\PartyMemberPortInterface;
use App\Party\Application\Port\PartySessionPortInterface;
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
 * The rows are written in one transaction, so a party never exists without its host's
 * participation, invitation and first item. The events leave after the commit.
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
    ) {
    }

    #[AsMessageHandler]
    public function __invoke(CreatePartySessionCommand $command): SyncedPartySession
    {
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
        $host = $command->getHostUserId();
        $session = $this->sessionPort->createSession($host, PartyKind::WatchParty, $command->getMaxMembers());

        // The item refers to the stored party, and the party then to the stored item.
        $item = PartyItem::queue($session, MediaKind::Video, $command->getVideoId(), $host, position: 0);
        $this->items->save($item);
        $session->cue($item);
        $this->sessionPort->save($session);

        $this->memberPort->join($host, $session->getId());

        // No row lock is taken: the party is not committed yet, so no other change of its
        // invitations can run beside this one.
        $this->invitationPort->invite($host, $session->getId());

        return $session;
    }
}
