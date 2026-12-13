<?php

declare(strict_types=1);

namespace App\Party\Application\Port;

use App\Party\Application\DTO\PartyPlaybackCoverage;
use App\Party\Application\DTO\PartyPlaybackGrant;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\ValueObject\LibraryReadScope;

/**
 * The party playback grant. A live member of an active party who is not barred from it may play
 * the party's current item and every item waiting in its queue, also from libraries they cannot
 * see. Playback consults the grant only for a request that names the party, and only after the
 * member's own library access refused it. Every answer reads the party as it is stored now, so a
 * leave, a removal, the party's end or the item leaving the queue ends the grant at the next read.
 */
interface PartyPlaybackGrantPortInterface
{
    /**
     * The grant a request that names the party claims for the user's playback of the media; null
     * when the party is not active, the user takes no live part in it or is barred from it, or the
     * media is neither its current item nor waiting in its queue. When the media is queued more
     * than once, the current item wins over the first waiting one.
     */
    public function grant(Uuid $userId, PublicId $partyId, Uuid $mediaId): ?PartyPlaybackGrant;

    /** The grant a playback started under it recorded, while it still holds for the same item. */
    public function regrant(Uuid $userId, Uuid $partyId, Uuid $itemId): ?PartyPlaybackGrant;

    /**
     * A scope that admits only the libraries holding the granted video, for reads about that one
     * video: its source, its tracks and its subtitles.
     */
    public function videoScope(PartyPlaybackGrant $grant): LibraryReadScope;

    /** Whom the party's grant covers now, and for which items; nobody once the party has ended. */
    public function coverage(Uuid $partyId): PartyPlaybackCoverage;

    /**
     * Refuses one more encoded playback while the playbacks that hold the party's transcode slots
     * fill the party's limit.
     *
     * @throws ConflictException carrying the party refusal code for a stream that is not free
     */
    public function assertSlotFree(int $playbacksHoldingSlots): void;
}
