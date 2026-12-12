<?php

declare(strict_types=1);

namespace App\Party\Domain\Model;

use App\Party\Domain\ValueObject\LeaveReason;
use App\Party\Domain\ValueObject\MemberState;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

/**
 * A user's participation in one party: live from joining until leaving, then the record that
 * they took part. A user has one participation per party; joining again resumes it.
 */
final class PartyParticipant
{
    private function __construct(
        private PartyParticipantState $state,
    ) {
    }

    public static function join(Uuid $userId, Uuid $sessionId): self
    {
        $now = new DateTimeImmutable();

        return new self(new PartyParticipantState(
            id: new Uuid(),
            publicId: new PublicId(),
            userId: $userId,
            sessionId: $sessionId,
            joinedAt: $now,
            updatedAt: $now,
        ));
    }

    /**
     * Reconstitute a PartyParticipant from persistence.
     *
     * This is intended for use by the repository layer only.
     */
    public static function reconstitute(PartyParticipantState $state): self
    {
        return new self($state);
    }

    /** Ends the participation and records why; the participation itself stays. */
    public function leave(LeaveReason $reason): void
    {
        $now = new DateTimeImmutable();
        $this->state->leftAt = $now;
        $this->state->leaveReason = $reason;
        $this->state->updatedAt = $now;
    }

    /** Resumes a participation that ended: the participant joins again now and follows the party. */
    public function rejoin(): void
    {
        $now = new DateTimeImmutable();
        $this->state->joinedAt = $now;
        $this->state->leftAt = null;
        $this->state->leaveReason = null;
        $this->state->memberState = MemberState::Following;
        $this->state->updatedAt = $now;
    }

    public function isLive(): bool
    {
        return $this->state->leftAt === null;
    }

    /**
     * Whether the user is a member of the party: a live participant, or one whose participation
     * ended only because the party ended, who keeps seeing the ended party until they leave it.
     */
    public function isMember(): bool
    {
        return $this->isLive() || $this->state->leaveReason === LeaveReason::PartyEnded;
    }

    public function setAudioProfile(?string $profileId): void
    {
        $this->state->audioProfileId = $profileId;
        $this->state->updatedAt = new DateTimeImmutable();
    }

    public function setSubtitleTrack(?string $trackId): void
    {
        $this->state->subtitleTrackId = $trackId;
        $this->state->updatedAt = new DateTimeImmutable();
    }

    public function getId(): Uuid
    {
        return $this->state->id;
    }

    public function getPublicId(): PublicId
    {
        return $this->state->publicId;
    }

    public function getUserId(): Uuid
    {
        return $this->state->userId;
    }

    public function getSessionId(): Uuid
    {
        return $this->state->sessionId;
    }

    /** When the participant last joined; a rejoin moves it. */
    public function getJoinedAt(): DateTimeImmutable
    {
        return $this->state->joinedAt;
    }

    public function getLeftAt(): ?DateTimeImmutable
    {
        return $this->state->leftAt;
    }

    public function getLeaveReason(): ?LeaveReason
    {
        return $this->state->leaveReason;
    }

    public function getMemberState(): MemberState
    {
        return $this->state->memberState;
    }

    public function getFollowDevice(): ?string
    {
        return $this->state->followDevice;
    }

    public function getLeaseExpiresAt(): ?DateTimeImmutable
    {
        return $this->state->leaseExpiresAt;
    }

    public function getAudioProfileId(): ?string
    {
        return $this->state->audioProfileId;
    }

    public function getSubtitleTrackId(): ?string
    {
        return $this->state->subtitleTrackId;
    }

    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->state->updatedAt;
    }

    public function getState(): PartyParticipantState
    {
        return $this->state;
    }
}
