<?php

declare(strict_types=1);

namespace App\Party\Domain\Model;

use App\Party\Domain\ValueObject\LeaveReason;
use App\Party\Domain\ValueObject\MemberState;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

/**
 * Internal state for the PartyParticipant aggregate root.
 *
 * Only the aggregate root and its repository implementation use this class.
 */
final class PartyParticipantState
{
    /**
     * @param ?DateTimeImmutable $leftAt         null while the participant is in the party
     * @param ?LeaveReason       $leaveReason    set exactly when $leftAt is
     * @param ?string            $followDevice   the playback client ID of the one device that plays the party for the participant
     * @param ?DateTimeImmutable $leaseExpiresAt when the following device counts as away unless it reports again
     */
    public function __construct(
        public readonly Uuid $id,
        public readonly PublicId $publicId,
        public readonly Uuid $userId,
        public readonly Uuid $sessionId,
        public DateTimeImmutable $joinedAt,
        public ?DateTimeImmutable $leftAt = null,
        public ?LeaveReason $leaveReason = null,
        public MemberState $memberState = MemberState::Following,
        public ?string $followDevice = null,
        public ?DateTimeImmutable $leaseExpiresAt = null,
        public ?string $audioProfileId = null,
        public ?string $subtitleTrackId = null,
        public DateTimeImmutable $updatedAt = new DateTimeImmutable(),
    ) {
    }
}
