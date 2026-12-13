<?php

declare(strict_types=1);

namespace App\Party\Domain\Model;

use App\Party\Domain\ValueObject\LeaveReason;
use App\Party\Domain\ValueObject\MemberState;
use App\Party\Domain\ValueObject\SyncHealth;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

/**
 * A user's participation in one party: live from joining until leaving, then the record that
 * they took part. A user has one participation per party; joining again resumes it.
 *
 * While live, the participant holds a lease on the database clock that its following device
 * renews with every report; once the lease runs out the participant is away.
 */
final class PartyParticipant
{
    /** Seconds a join or a report from the following device keeps the participant present. */
    public const int LEASE_SECONDS = 60;

    private function __construct(
        private PartyParticipantState $state,
    ) {
    }

    /** Joins at the instant, which the lease counts from; without one, at the PHP clock's now. */
    public static function join(Uuid $userId, Uuid $sessionId, ?DateTimeImmutable $at = null): self
    {
        $at ??= new DateTimeImmutable();

        return new self(new PartyParticipantState(
            id: new Uuid(),
            publicId: new PublicId(),
            userId: $userId,
            sessionId: $sessionId,
            joinedAt: $at,
            leaseExpiresAt: self::leaseFrom($at),
            updatedAt: $at,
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
    public function leave(LeaveReason $reason, ?DateTimeImmutable $at = null): void
    {
        $at ??= new DateTimeImmutable();
        $this->state->leftAt = $at;
        $this->state->leaveReason = $reason;
        $this->state->updatedAt = $at;
    }

    /** Resumes a participation that ended: the participant joins again at the instant and follows the party. */
    public function rejoin(?DateTimeImmutable $at = null): void
    {
        $at ??= new DateTimeImmutable();
        $this->state->joinedAt = $at;
        $this->state->leftAt = null;
        $this->state->leaveReason = null;
        $this->state->memberState = MemberState::Following;
        $this->state->followDevice = null;
        $this->state->leaseExpiresAt = self::leaseFrom($at);
        $this->state->syncHealth = null;
        $this->state->itemLoaded = false;
        $this->state->holdUsed = false;
        $this->state->updatedAt = $at;
    }

    /**
     * Makes the device the one that plays the party for the participant, and follows the party
     * from its live position there.
     */
    public function followOn(string $device, DateTimeImmutable $at): void
    {
        $this->state->followDevice = $device;
        $this->state->memberState = MemberState::Following;
        $this->renewLease($at);
    }

    /**
     * Whether a report from the device speaks for the participant: it comes from the following
     * device, or no device follows yet and this one takes the role.
     */
    public function isFollowedOn(string $device): bool
    {
        return $this->state->followDevice === null || $this->state->followDevice === $device;
    }

    /** Makes the device the following one when none follows yet. */
    public function claimDevice(string $device): void
    {
        $this->state->followDevice ??= $device;
    }

    /** Extends the lease from the instant; an away participant is back and follows the party. */
    public function renewLease(DateTimeImmutable $at): void
    {
        $this->state->leaseExpiresAt = self::leaseFrom($at);
        if ($this->state->memberState === MemberState::Away) {
            $this->state->memberState = MemberState::Following;
        }
        $this->state->updatedAt = $at;
    }

    /** Whether the lease still holds at the instant. */
    public function isPresentAt(DateTimeImmutable $at): bool
    {
        return $this->state->leaseExpiresAt !== null && $this->state->leaseExpiresAt > $at;
    }

    /** Whether the participant may take the host role at the instant: not away, and the lease still holds. */
    public function canHostAt(DateTimeImmutable $at): bool
    {
        return $this->state->memberState !== MemberState::Away && $this->isPresentAt($at);
    }

    public function markAway(): void
    {
        $this->state->memberState = MemberState::Away;
    }

    /** Plays on their own from now on: the party no longer moves the participant's playback or waits for it. */
    public function stepOut(): void
    {
        if ($this->state->memberState === MemberState::Following) {
            $this->state->memberState = MemberState::SteppedOut;
        }
    }

    /** Back to the party's live position after stepping out. */
    public function returnToParty(): void
    {
        if ($this->state->memberState === MemberState::SteppedOut) {
            $this->state->memberState = MemberState::Following;
        }
    }

    /** Stores the latest sync report from the following device. */
    public function recordSync(SyncHealth $health, ?float $position, ?float $drift): void
    {
        $this->state->syncHealth = $health;
        $this->state->reportedPosition = $position;
        $this->state->reportedDrift = $drift;
    }

    /** The player has loaded the current item and can start it. */
    public function markItemLoaded(): void
    {
        $this->state->itemLoaded = true;
    }

    /** A hold ran its full length while the participant buffered; the item holds for them no more. */
    public function spendHold(): void
    {
        $this->state->holdUsed = true;
    }

    /** A new current item: nothing is loaded for it yet, and its hold is unspent. Stepped-out participants come back. */
    public function startItem(): void
    {
        $this->state->itemLoaded = false;
        $this->state->holdUsed = false;
        $this->returnToParty();
    }

    public function isFollowing(): bool
    {
        return $this->isLive() && $this->state->memberState === MemberState::Following;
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

    /** Null until the following device first reports. */
    public function getSyncHealth(): ?SyncHealth
    {
        return $this->state->syncHealth;
    }

    /** Whether the following device has loaded the party's current item. */
    public function hasLoadedItem(): bool
    {
        return $this->state->itemLoaded;
    }

    /** Whether a hold already ran its full length for the participant on the current item. */
    public function hasSpentHold(): bool
    {
        return $this->state->holdUsed;
    }

    /** The position, in seconds, the following device last reported. */
    public function getReportedPosition(): ?float
    {
        return $this->state->reportedPosition;
    }

    /** The following device's last reported distance from the party's position, in seconds; positive when ahead. */
    public function getReportedDrift(): ?float
    {
        return $this->state->reportedDrift;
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

    private static function leaseFrom(DateTimeImmutable $at): DateTimeImmutable
    {
        return $at->modify('+' . self::LEASE_SECONDS . ' seconds');
    }
}
