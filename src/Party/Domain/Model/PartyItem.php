<?php

declare(strict_types=1);

namespace App\Party\Domain\Model;

use App\Party\Domain\Exception\MediaKindMismatchException;
use App\Party\Domain\ValueObject\ItemState;
use App\Party\Domain\ValueObject\MediaKind;
use App\Party\Domain\ValueObject\PartyItemSnapshot;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

/**
 * A video or song in a party's queue, with the member who added it.
 *
 * Deleting its media leaves the item in the queue without a media reference: it is then
 * unavailable, and the party's recap still lists it.
 */
final class PartyItem
{
    private function __construct(
        private PartyItemState $state,
    ) {
    }

    /**
     * Queues the media in the party at the position, with what it shows.
     *
     * @throws MediaKindMismatchException when the party's kind does not play this kind of media
     */
    public static function queue(
        SyncedPartySession $party,
        MediaKind $mediaKind,
        Uuid $mediaId,
        Uuid $addedBy,
        int $position,
        PartyItemSnapshot $snapshot = new PartyItemSnapshot(title: ''),
    ): self {
        if (!$party->getKind()->plays($mediaKind)) {
            throw new MediaKindMismatchException($party->getKind());
        }

        return new self(new PartyItemState(
            id: new Uuid(),
            sessionId: $party->getId(),
            position: $position,
            mediaKind: $mediaKind,
            mediaId: $mediaId,
            state: ItemState::Queued,
            addedBy: $addedBy,
            addedAt: new DateTimeImmutable(),
            snapshot: $snapshot,
        ));
    }

    /**
     * Reconstitute a PartyItem from persistence.
     *
     * This is intended for use by the repository layer only.
     */
    public static function reconstitute(PartyItemState $state): self
    {
        return new self($state);
    }

    public function isUnavailable(): bool
    {
        return $this->state->mediaId === null;
    }

    public function isQueued(): bool
    {
        return $this->state->state === ItemState::Queued;
    }

    /** The timeline played the item to its end. */
    public function markPlayed(): void
    {
        $this->state->state = ItemState::Played;
    }

    /** The timeline left the item before its end, or passed it over. */
    public function markSkipped(): void
    {
        $this->state->state = ItemState::Skipped;
    }

    /** Gives the item another place in the queue. */
    public function moveTo(int $position): void
    {
        $this->state->position = $position;
    }

    public function getId(): Uuid
    {
        return $this->state->id;
    }

    public function getPublicId(): PublicId
    {
        return $this->state->publicId;
    }

    public function getSessionId(): Uuid
    {
        return $this->state->sessionId;
    }

    public function getPosition(): int
    {
        return $this->state->position;
    }

    public function getMediaKind(): MediaKind
    {
        return $this->state->mediaKind;
    }

    /** The video or song, by the media kind; null once that media is deleted. */
    public function getMediaId(): ?Uuid
    {
        return $this->state->mediaId;
    }

    /** Orders items by their media ID. The foreign keys of items saved in this order lock the titles as a deletion of them does. */
    public static function compareTitles(self $one, self $other): int
    {
        return strcmp((string) $one->getMediaId(), (string) $other->getMediaId());
    }

    public function getItemState(): ItemState
    {
        return $this->state->state;
    }

    /** Null once the adder's account is deleted. */
    public function getAddedBy(): ?Uuid
    {
        return $this->state->addedBy;
    }

    public function getAddedAt(): DateTimeImmutable
    {
        return $this->state->addedAt;
    }

    public function getSnapshot(): PartyItemSnapshot
    {
        return $this->state->snapshot;
    }

    public function getState(): PartyItemState
    {
        return $this->state;
    }
}
