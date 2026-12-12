<?php

declare(strict_types=1);

namespace App\Party\Application\Port;

use App\Party\Application\DTO\PartyMedia;
use App\Party\Application\DTO\PartyMediaReference;
use App\Party\Application\Exception\PartyMediaNotFoundException;
use App\Shared\Domain\Model\Uuid;

/**
 * The media members put in a party, as each of them sees it in their own libraries: an item
 * joins the queue only when the member who adds it can see its media.
 */
interface PartyMediaPortInterface
{
    /**
     * What the reference names, in play order: one video or song, or an album's songs by disc and
     * track number.
     *
     * @return non-empty-list<PartyMedia>
     *
     * @throws PartyMediaNotFoundException when the media does not exist, the user cannot see it, or an album holds no song
     */
    public function resolve(Uuid $userId, PartyMediaReference $reference): array;

    /**
     * The episodes of the series that follow the episode the video plays as, each in its own
     * file, in series order, as the user sees them and whether or not the user has watched them;
     * at most $limit.
     *
     * @return list<PartyMedia>
     */
    public function followingEpisodes(Uuid $userId, PartyMedia $episode, int $limit): array;
}
