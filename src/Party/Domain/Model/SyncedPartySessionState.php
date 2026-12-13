<?php

declare(strict_types=1);

namespace App\Party\Domain\Model;

use App\Party\Domain\ValueObject\DeadlineKind;
use App\Party\Domain\ValueObject\PartyKind;
use App\Party\Domain\ValueObject\PlaybackState;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

/**
 * Internal state for SyncedPartySession aggregate root.
 *
 * This class is mutable and should only be used by the aggregate root
 * and its repository implementation.
 */
final class SyncedPartySessionState
{
    /**
     * @param ?Uuid              $hostUserId       null once the host's account is deleted
     * @param ?Uuid              $currentItemId    the queued item the timeline plays
     * @param float              $anchorPosition   the current item's position at $anchorAt, in seconds
     * @param ?DateTimeImmutable $anchorAt         when the timeline last took its position; null before it ever did
     * @param ?DeadlineKind      $stateDeadlineKind what the pending state deadline ends, with $stateDeadlineAt
     * @param ?DateTimeImmutable $deadlineAt       the earliest instant at which anything about the party falls due
     * @param ?DateTimeImmutable $endedAt          null while the party runs
     * @param bool               $endedByAdministrator whether an administrator ended the party; false while it runs
     * @param ?Uuid              $roomId           the party room it was started in; null without one, and once the room is deleted
     */
    public function __construct(
        public readonly Uuid $id,
        public readonly PublicId $publicId,
        public readonly PartyKind $kind,
        public ?Uuid $hostUserId,
        public readonly int $maxMembers,
        public readonly ?Uuid $roomId = null,
        public bool $controlShared = false,
        public bool $waitForEveryone = false,
        public ?Uuid $currentItemId = null,
        public PlaybackState $playState = PlaybackState::Stopped,
        public float $anchorPosition = 0.0,
        public ?DateTimeImmutable $anchorAt = null,
        public int $revision = 0,
        public ?DeadlineKind $stateDeadlineKind = null,
        public ?DateTimeImmutable $stateDeadlineAt = null,
        public ?DateTimeImmutable $deadlineAt = null,
        public ?DateTimeImmutable $endedAt = null,
        public bool $endedByAdministrator = false,
        public readonly DateTimeImmutable $createdAt = new DateTimeImmutable(),
        public DateTimeImmutable $updatedAt = new DateTimeImmutable(),
    ) {
    }
}
