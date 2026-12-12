<?php

declare(strict_types=1);

namespace App\Party\Domain\Model;

use App\Party\Domain\ValueObject\ItemState;
use App\Party\Domain\ValueObject\MediaKind;
use App\Party\Domain\ValueObject\PartyItemSnapshot;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

/**
 * Internal state for the PartyItem aggregate root.
 *
 * Only the aggregate root and its repository implementation use this class.
 */
final class PartyItemState
{
    /**
     * @param int   $position the item's place in its party's queue, ascending
     * @param ?Uuid $mediaId  the video or song, by $mediaKind; null once that media is deleted
     * @param ?Uuid $addedBy  null once the adder's account is deleted
     */
    public function __construct(
        public readonly Uuid $id,
        public readonly Uuid $sessionId,
        public int $position,
        public readonly MediaKind $mediaKind,
        public readonly ?Uuid $mediaId,
        public ItemState $state,
        public readonly ?Uuid $addedBy,
        public readonly DateTimeImmutable $addedAt,
        public readonly PublicId $publicId = new PublicId(),
        public readonly PartyItemSnapshot $snapshot = new PartyItemSnapshot(title: ''),
    ) {
    }
}
