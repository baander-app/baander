<?php

declare(strict_types=1);

namespace App\Party\Application\DTO;

use App\Party\Domain\Model\SyncedPartySession;
use App\Shared\Domain\Model\PublicId;

final readonly class PartySessionView
{
    /**
     * @param ?PublicId $hostUserId null once the host's account is gone
     * @param ?PublicId $videoId    the current item's video; null without a current item, for a song, or once the video is gone
     */
    public function __construct(
        public SyncedPartySession $model,
        public ?PublicId $hostUserId,
        public ?PublicId $videoId,
    ) {
    }
}
