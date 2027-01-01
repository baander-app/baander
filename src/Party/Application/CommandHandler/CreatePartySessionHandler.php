<?php

declare(strict_types=1);

namespace App\Party\Application\CommandHandler;

use App\Party\Application\Command\CreatePartySessionCommand;
use App\Party\Application\DTO\PartyMedia;
use App\Party\Application\DTO\PartyMediaType;
use App\Party\Application\Exception\PartyMediaNotFoundException;
use App\Party\Application\Exception\PartyRefusal;
use App\Party\Application\Exception\PartyRefusedException;
use App\Party\Application\Port\PartyInvitationPortInterface;
use App\Party\Application\Port\PartyMemberPortInterface;
use App\Party\Application\Port\PartySessionPortInterface;
use App\Party\Application\Port\PartyUserLockPortInterface;
use App\Party\Application\Service\HostingEligibility;
use App\Party\Application\Service\PartyLimits;
use App\Party\Application\Service\PartyQueueing;
use App\Party\Application\Service\PartyTimelines;
use App\Party\Domain\Event\MemberJoined;
use App\Party\Domain\Event\PartySessionCreated;
use App\Party\Domain\Model\PartyItem;
use App\Party\Domain\Model\PartyRoom;
use App\Party\Domain\Model\SyncedPartySession;
use App\Party\Domain\Repository\PartyItemRepositoryInterface;
use App\Party\Domain\Repository\PartyRoomRepositoryInterface;
use App\Party\Domain\Service\PartyTimeline;
use App\Party\Domain\ValueObject\MemberRole;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Creates a party whose creator is its host, takes part in it and holds an invitation, and
 * whose queue begins with the item the creator named, cued as the current item. From the
 * creator's current playback, the queue they had follows and the item plays at once from where
 * they were; from an episode, the series' following episodes follow, once, at creation.
 *
 * The creator must see each item in their own libraries, as for an add: the first item answers
 * as unknown otherwise, and what they cannot see of their current queue stays out. The queue
 * holds at most the queue limit. Catalogue reads run before the transaction.
 *
 * Parties must be switched on, the creator allowed to host and live in no other party, which
 * they leave first. The rows are written in one transaction, so a party never exists without its
 * host's participation, invitation and first item. That transaction first locks the creator's row
 * FOR SHARE, as a join does, and then counts the running parties under the creations lock, so two
 * creations for the last place under the concurrent limit cannot both pass. A creation and a join
 * of the same user that both pass the check for another party meet at the unique index on live
 * participations, which refuses the second with the same answer. The events leave after the
 * commit.
 *
 * A party in a party room starts only by the room's owner, and only while no other party runs in
 * it. The transaction locks the room's row after the creator's, so two starts in one room, and a
 * start and the room's deletion, take turns, and the second start finds the first running.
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
        private PartyQueueing $queueing,
        private PartyUserLockPortInterface $userLocks,
        private PartyRoomRepositoryInterface $rooms,
    ) {
    }

    /**
     * @throws PartyRefusedException       when parties are switched off, the creator may not host, takes part in another party, as many parties run as the server allows, or a party runs in the room
     * @throws PartyMediaNotFoundException when the first item does not exist or the creator cannot see it
     * @throws NotFoundException           when the named party room does not exist
     * @throws InvalidInputException       when an item is of a kind the party does not play
     * @throws AccessDeniedException       when the creator's account was disabled or deleted meanwhile, or the room is not theirs
     */
    #[AsMessageHandler]
    public function __invoke(CreatePartySessionCommand $command): SyncedPartySession
    {
        $this->limits->requirePartiesOn();
        if (!$this->hosting->mayHost($command->hostUserId)) {
            throw new PartyRefusedException(PartyRefusal::MayNotHost);
        }
        $roomId = $command->roomId === null ? null : $this->ownedRoom($command->roomId, $command->hostUserId)->getId();
        $this->refuseAPartyElsewhere($command->hostUserId);

        $media = $this->media($command);
        $session = $this->transaction->run(fn (): SyncedPartySession => $this->create($command, $media, $roomId));

        $this->eventDispatcher->dispatch(new PartySessionCreated(
            sessionId: $session->getId(),
            hostUserId: $command->hostUserId,
            kind: $session->getKind(),
            maxMembers: $command->maxMembers,
        ));

        $this->eventDispatcher->dispatch(new MemberJoined(
            sessionId: $session->getId(),
            userId: $command->hostUserId,
            role: MemberRole::Host->value,
        ));

        return $session;
    }

    /**
     * What the party queues, the first item first, up to the queue limit.
     *
     * @return non-empty-list<PartyMedia>
     */
    private function media(CreatePartySessionCommand $command): array
    {
        $host = $command->hostUserId;
        $first = $this->queueing->resolve($host, $command->kind, $command->item);
        $following = $command->queue === [] && $command->item->type === PartyMediaType::Episode
            ? $this->queueing->followingEpisodes($host, $first[0], PartyTimeline::QUEUE_LIMIT - count($first))
            : $this->queueing->resolveVisible($host, $command->kind, $command->queue);

        return array_slice([...$first, ...$following], 0, PartyTimeline::QUEUE_LIMIT);
    }

    /**
     * @throws NotFoundException     when no party room has the public ID
     * @throws AccessDeniedException when the room is not the user's
     */
    private function ownedRoom(PublicId $roomId, Uuid $userId): PartyRoom
    {
        $room = $this->rooms->findByPublicId($roomId) ?? throw new NotFoundException('Party room not found.');

        return $room->isOwnedBy($userId) ? $room : throw new AccessDeniedException('Only the room\'s owner starts parties in it.');
    }

    /** @param non-empty-list<PartyMedia> $media */
    private function create(CreatePartySessionCommand $command, array $media, ?Uuid $roomId): SyncedPartySession
    {
        if (!$this->userLocks->holdForJoin($command->hostUserId)) {
            throw new AccessDeniedException('This account cannot start parties.');
        }
        if ($roomId !== null) {
            $this->refuseABusyRoom($roomId);
        }
        $this->refuseAPartyElsewhere($command->hostUserId);
        $this->sessionPort->lockCreations();
        if ($this->sessionPort->countRunning() >= $this->limits->concurrentLimit()) {
            throw new PartyRefusedException(PartyRefusal::ConcurrentLimit);
        }

        $host = $command->hostUserId;
        $now = $this->timelines->now();
        $session = $this->sessionPort->createSession($host, $command->kind, $command->maxMembers, $roomId);

        // The items refer to the stored party, and the party then to its stored first item.
        $items = $this->queueing->items($session, $host, $media, position: 0);
        $byTitle = $items;
        usort($byTitle, PartyItem::compareTitles(...));
        foreach ($byTitle as $item) {
            $this->items->save($item);
        }
        $session->cue($items[0], $now);
        // From current playback the item already plays, so there is no ready check to wait for.
        if ($command->startsPlaying()) {
            $session->play($now, $command->position);
        }

        $participant = $this->memberPort->join($host, $session->getId(), $now);
        $this->timelines->schedule($session, [$participant], $items);
        $this->sessionPort->save($session);

        // No row lock is taken: the party is not committed yet, so no other change of its
        // invitations can run beside this one.
        $this->invitationPort->invite($host, $session->getId());

        return $session;
    }

    /** Locks the room's row, which the owner cannot change, and refuses while a party runs in it. */
    private function refuseABusyRoom(Uuid $roomId): void
    {
        if ($this->rooms->lock($roomId) === null) {
            throw new NotFoundException('Party room not found.');
        }
        if ($this->sessionPort->findRunningInRoom($roomId) !== null) {
            throw new PartyRefusedException(PartyRefusal::RoomBusy);
        }
    }

    private function refuseAPartyElsewhere(Uuid $userId): void
    {
        if ($this->sessionPort->findActiveSessionsForMember($userId) !== []) {
            throw new PartyRefusedException(PartyRefusal::InAnotherParty);
        }
    }
}
