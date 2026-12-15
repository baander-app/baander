<?php

declare(strict_types=1);

namespace App\Party\Application\Service;

use App\Party\Application\DTO\PartyLinkPreview;
use App\Party\Application\DTO\PartyRoomMemberView;
use App\Party\Application\DTO\PartyRoomPastParty;
use App\Party\Application\DTO\PartyRoomPreview;
use App\Party\Application\DTO\PartyRoomView;
use App\Party\Application\DTO\PartyViewerStatus;
use App\Party\Application\Port\PartyPublicIdentityPortInterface;
use App\Party\Application\Port\PartyRoomReadPortInterface;
use App\Party\Application\Port\PartySessionPortInterface;
use App\Shared\Application\Exception\NotFoundException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Party rooms as their owners, their links' visitors and super admins read them. Any signed-in
 * user opens a room's link and lists the recaps of the room's parties they took part in; only the
 * owner reads the people the room remembers.
 */
final readonly class PartyRoomViews
{
    public function __construct(
        private PartyRoomAccess $access,
        private PartyRoomReadPortInterface $reads,
        private PartySessionPortInterface $sessions,
        private PartyTimelines $timelines,
        private PartyLinkPreviews $previews,
        private PartyPublicIdentityPortInterface $identities,
    ) {
    }

    /** @return list<PartyRoomView> the rooms the user owns, the oldest first */
    public function roomsOf(Uuid $ownerUserId): array
    {
        return $this->reads->roomsOf($ownerUserId);
    }

    /** @return list<PartyRoomView> every room on the server, the oldest first */
    public function all(): array
    {
        return $this->reads->all();
    }

    /** @throws NotFoundException when the room was deleted meanwhile */
    public function room(Uuid $roomId): PartyRoomView
    {
        return $this->reads->room($roomId) ?? throw new NotFoundException('Party room not found.');
    }

    /** @throws NotFoundException when no party room has the public ID */
    public function named(PublicId $roomId): PartyRoomView
    {
        return $this->access->room($roomId)->getId() |> $this->room(...);
    }

    /**
     * The room, its owner and the party running in it as its own link shows it to the viewer. The
     * party is observed without its row lock, settled at the database clock's now, so a party
     * whose end fell due leaves the room waiting before a turn stores the end.
     *
     * @throws NotFoundException when no party room has the public ID
     */
    public function preview(PublicId $roomId, Uuid $viewer): PartyRoomPreview
    {
        $room = $this->access->room($roomId);

        return new PartyRoomPreview(
            $room->getPublicId(),
            $room->getName(),
            $this->identities->userName($room->getOwnerUserId()),
            $this->runningParty($room->getId(), $viewer),
        );
    }

    /**
     * @return list<PartyRoomMemberView> the people the room remembers, the first remembered first
     *
     * @throws NotFoundException     when no party room has the public ID
     * @throws AccessDeniedException when the room is not the user's
     */
    public function remembered(PublicId $roomId, Uuid $ownerUserId): array
    {
        return $this->access->owned($roomId, $ownerUserId)->getId()
            |> $this->reads->remembered(...);
    }

    /**
     * @return list<PartyRoomPastParty> the room's ended parties whose recap the viewer reads, the latest end first
     *
     * @throws NotFoundException when no party room has the public ID
     */
    public function pastParties(PublicId $roomId, Uuid $viewer): array
    {
        return $this->reads->pastParties($this->access->room($roomId)->getId(), $viewer);
    }

    private function runningParty(Uuid $roomId, Uuid $viewer): ?PartyLinkPreview
    {
        $running = $this->sessions->findRunningInRoom($roomId);
        if ($running === null) {
            return null;
        }

        $party = $this->timelines->observe($running->getId());
        $preview = $this->previews->preview($party->session, $viewer, $party->observedAt);

        return $preview->status === PartyViewerStatus::Ended ? null : $preview;
    }
}
