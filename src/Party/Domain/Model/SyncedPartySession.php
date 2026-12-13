<?php

declare(strict_types=1);

namespace App\Party\Domain\Model;

use App\Party\Domain\ValueObject\DeadlineKind;
use App\Party\Domain\ValueObject\MemberRole;
use App\Party\Domain\ValueObject\PartyKind;
use App\Party\Domain\ValueObject\PlaybackState;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * A watch party or a jam: its kind, its host and the timeline every following member plays.
 *
 * The timeline changes at instants its caller passes in, read from the database clock, so the
 * anchor every member follows and the deadlines it falls due at share one clock. The queue's
 * items, the participants, invitations, bars and join requests are aggregates of their own that
 * refer to the party.
 */
final class SyncedPartySession
{
    private function __construct(
        private SyncedPartySessionState $state,
    ) {
    }

    /** @param ?Uuid $roomId the party room the party starts in */
    public static function create(
        Uuid $hostUserId,
        PartyKind $kind,
        int $maxMembers = 10,
        ?Uuid $roomId = null,
    ): self {
        if ($maxMembers < 2) {
            throw new InvalidArgumentException('Max members must be at least 2.');
        }

        return new self(new SyncedPartySessionState(
            id: new Uuid(),
            publicId: new PublicId(),
            kind: $kind,
            hostUserId: $hostUserId,
            maxMembers: $maxMembers,
            roomId: $roomId,
        ));
    }

    /**
     * Reconstitute a SyncedPartySession from persistence.
     *
     * This is intended for use by the repository layer only.
     */
    public static function reconstitute(SyncedPartySessionState $state): self
    {
        return new self($state);
    }

    /**
     * Makes the item the timeline's current item, stopped at its start, with no state deadline,
     * at the instant; without one, at the PHP clock's now.
     */
    public function cue(PartyItem $item, ?DateTimeImmutable $at = null): void
    {
        if (!$item->getSessionId()->equals($this->state->id)) {
            throw new InvalidArgumentException('The item is queued in another party.');
        }

        $this->state->currentItemId = $item->getId();
        $this->state->playState = PlaybackState::Stopped;
        $this->clearStateDeadline();
        $this->anchor(0.0, $at ?? new DateTimeImmutable());
    }

    /** Plays from the position, or from where the timeline stands at the instant. */
    public function play(DateTimeImmutable $at, ?float $position = null): void
    {
        $this->anchor($position ?? $this->positionAt($at), $at);
        $this->state->playState = PlaybackState::Playing;
    }

    /** Holds the timeline where it stands at the instant. */
    public function pause(DateTimeImmutable $at): void
    {
        $this->anchor($this->positionAt($at), $at);
        $this->state->playState = PlaybackState::Paused;
    }

    /** Stops the timeline at the position, as at the end of an item or before one starts. */
    public function stop(float $position, DateTimeImmutable $at): void
    {
        $this->anchor($position, $at);
        $this->state->playState = PlaybackState::Stopped;
    }

    /** Moves the timeline to the position and keeps its play state. */
    public function seek(float $position, DateTimeImmutable $at): void
    {
        $this->anchor($position, $at);
    }

    public function scheduleStateDeadline(DeadlineKind $kind, DateTimeImmutable $at): void
    {
        $this->state->stateDeadlineKind = $kind;
        $this->state->stateDeadlineAt = $at;
    }

    public function clearStateDeadline(): void
    {
        $this->state->stateDeadlineKind = null;
        $this->state->stateDeadlineAt = null;
    }

    /** Records the earliest instant at which anything about the party falls due; null when nothing does. */
    public function scheduleDeadline(?DateTimeImmutable $at): void
    {
        $this->state->deadlineAt = $at;
    }

    /** Counts one more accepted change of what members see. */
    public function advanceRevision(): void
    {
        ++$this->state->revision;
    }

    public function shareControl(bool $shared): void
    {
        $this->state->controlShared = $shared;
    }

    public function setWaitForEveryone(bool $wait): void
    {
        $this->state->waitForEveryone = $wait;
    }

    /**
     * End the party: the timeline stops and nothing about the party falls due any more. The
     * party keeps the instant it first ended, without one the PHP clock's now, and whether an
     * administrator ended it then.
     */
    public function endSession(?DateTimeImmutable $at = null, bool $byAdministrator = false): void
    {
        $at ??= new DateTimeImmutable();
        if ($this->state->endedAt === null) {
            $this->state->endedAt = $at;
            $this->state->endedByAdministrator = $byAdministrator;
        }
        $this->state->playState = PlaybackState::Stopped;
        $this->clearStateDeadline();
        $this->state->deadlineAt = null;
        $this->state->updatedAt = $at;
    }

    /**
     * Transfer host role to another user.
     */
    public function transferHost(Uuid $newHostUserId): void
    {
        $this->state->hostUserId = $newHostUserId;
        $this->state->updatedAt = new DateTimeImmutable();
    }

    /** Leaves the party without a host: nobody steers it, and it ends when its current item does. */
    public function releaseHost(): void
    {
        $this->state->hostUserId = null;
    }

    public function isHostedBy(Uuid $userId): bool
    {
        return $this->state->hostUserId?->equals($userId) ?? false;
    }

    public function roleOf(Uuid $userId): MemberRole
    {
        return $this->isHostedBy($userId) ? MemberRole::Host : MemberRole::Member;
    }

    /**
     * The current item's position at the instant: the anchor position, plus the time since the
     * anchor instant while the party plays.
     */
    public function positionAt(DateTimeImmutable $at): float
    {
        if ($this->state->playState !== PlaybackState::Playing || $this->state->anchorAt === null) {
            return $this->state->anchorPosition;
        }

        return $this->state->anchorPosition + self::secondsBetween($this->state->anchorAt, $at);
    }

    /** Seconds from one instant to another, with microseconds: whole seconds would truncate the position members follow. */
    public static function secondsBetween(DateTimeImmutable $from, DateTimeImmutable $to): float
    {
        return (float) $to->format('U.u') - (float) $from->format('U.u');
    }

    public function getId(): Uuid
    {
        return $this->state->id;
    }

    public function getPublicId(): PublicId
    {
        return $this->state->publicId;
    }

    public function getKind(): PartyKind
    {
        return $this->state->kind;
    }

    /** Null once the host's account is deleted, and while no member who may host is left to take the role. */
    public function getHostUserId(): ?Uuid
    {
        return $this->state->hostUserId;
    }

    public function getMaxMembers(): int
    {
        return $this->state->maxMembers;
    }

    /** The party room the party was started in; null without one, and once the room is deleted. */
    public function getRoomId(): ?Uuid
    {
        return $this->state->roomId;
    }

    public function isControlShared(): bool
    {
        return $this->state->controlShared;
    }

    public function waitsForEveryone(): bool
    {
        return $this->state->waitForEveryone;
    }

    public function getCurrentItemId(): ?Uuid
    {
        return $this->state->currentItemId;
    }

    public function getPlaybackState(): PlaybackState
    {
        return $this->state->playState;
    }

    public function getAnchorPosition(): float
    {
        return $this->state->anchorPosition;
    }

    public function getAnchorAt(): ?DateTimeImmutable
    {
        return $this->state->anchorAt;
    }

    public function getRevision(): int
    {
        return $this->state->revision;
    }

    public function getStateDeadlineKind(): ?DeadlineKind
    {
        return $this->state->stateDeadlineKind;
    }

    public function getStateDeadlineAt(): ?DateTimeImmutable
    {
        return $this->state->stateDeadlineAt;
    }

    public function getDeadlineAt(): ?DateTimeImmutable
    {
        return $this->state->deadlineAt;
    }

    public function getEndedAt(): ?DateTimeImmutable
    {
        return $this->state->endedAt;
    }

    public function isActive(): bool
    {
        return $this->state->endedAt === null;
    }

    public function wasEndedByAdministrator(): bool
    {
        return $this->state->endedByAdministrator;
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->state->createdAt;
    }

    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->state->updatedAt;
    }

    public function getState(): SyncedPartySessionState
    {
        return $this->state;
    }

    private function anchor(float $position, DateTimeImmutable $at): void
    {
        if (!is_finite($position) || $position < 0.0) {
            throw new InvalidArgumentException('A timeline position is a finite number of seconds from the start.');
        }

        $this->state->anchorPosition = $position;
        $this->state->anchorAt = $at;
        $this->state->updatedAt = $at;
    }
}
