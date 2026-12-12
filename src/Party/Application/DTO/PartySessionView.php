<?php

declare(strict_types=1);

namespace App\Party\Application\DTO;

use App\Party\Domain\Model\SyncedPartySession;
use App\Shared\Domain\Model\PublicId;
use DateTimeImmutable;

final readonly class PartySessionView
{
    /**
     * @param ?PublicId                  $hostUserId  null once the host's account is gone, and while nobody hosts the party
     * @param ?PublicId                  $videoId     the current item's video; null without a current item, for a song, or once the video is gone
     * @param DateTimeImmutable          $observedAt  the database instant the party was read at, on the clock of its anchor instant
     * @param ?PartyItemView             $currentItem the item the timeline stands on
     * @param ?list<PartyMemberView>     $members     the party's members, for a read of the whole party; null for a listing
     * @param ?list<PartyQueueItemView>  $queue       every item of the party's queue in queue order, for a read of the whole party; null for a listing
     */
    public function __construct(
        public SyncedPartySession $model,
        public ?PublicId $hostUserId,
        public ?PublicId $videoId,
        public DateTimeImmutable $observedAt,
        public ?PartyItemView $currentItem = null,
        public ?array $members = null,
        public ?array $queue = null,
    ) {
    }
}
