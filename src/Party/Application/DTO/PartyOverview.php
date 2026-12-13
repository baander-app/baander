<?php

declare(strict_types=1);

namespace App\Party\Application\DTO;

use App\Party\Domain\ValueObject\PartyKind;
use App\Party\Domain\ValueObject\PlaybackState;
use App\Shared\Domain\Model\PublicId;
use DateTimeImmutable;

/**
 * A party as a super admin oversees it, read without taking part in it: who hosts it, the party
 * room it runs in, what it plays, who is in it, how long it has run and how many of its transcode
 * slots its members hold.
 */
final readonly class PartyOverview
{
    /**
     * @param ?PublicId                 $hostUserId          null while nobody hosts the party, and once the host's account is gone
     * @param ?PartyQueueItemView       $currentItem         the item the timeline stands on
     * @param list<PartyOverviewMember> $members             the live members, or for an ended party those it ended with, in joining order
     * @param bool                      $endedByAdministrator whether an administrator ended the party; false while it runs
     * @param DateTimeImmutable         $observedAt          the database instant the party was read at
     * @param int                       $transcodeSlotsInUse the member playbacks that hold one of the party's transcode slots, as its limit counts them
     * @param ?PublicId                 $roomId              the party room the party was started in; null without one, and once the room is deleted
     */
    public function __construct(
        public PublicId $publicId,
        public PartyKind $kind,
        public ?PublicId $hostUserId,
        public ?string $hostName,
        public ?PartyQueueItemView $currentItem,
        public PlaybackState $playbackState,
        public array $members,
        public int $maxMembers,
        public DateTimeImmutable $startedAt,
        public ?DateTimeImmutable $endedAt,
        public bool $endedByAdministrator,
        public DateTimeImmutable $observedAt,
        public int $transcodeSlotsInUse,
        public ?PublicId $roomId = null,
        public ?string $roomName = null,
    ) {
    }

    /** Whole seconds from the party's start to its end, or while it runs to the instant it was read at. */
    public function runningSeconds(): int
    {
        return max(0, ($this->endedAt ?? $this->observedAt)->getTimestamp() - $this->startedAt->getTimestamp());
    }
}
