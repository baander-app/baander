<?php

declare(strict_types=1);

namespace App\Party\Application\Port;

use App\Party\Application\Exception\PartyMediaNotFoundException;
use App\Shared\Domain\Model\Uuid;

/**
 * Checks the media a party refers to against the playback authority.
 */
interface PartyMediaAccessPortInterface
{
    /**
     * Confirms that the authenticated user may play the video.
     *
     * @throws PartyMediaNotFoundException when the video does not exist or the user may not play it
     */
    public function assertCanPlay(Uuid $videoId): void;
}
