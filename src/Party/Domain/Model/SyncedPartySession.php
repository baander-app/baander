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
use RuntimeException;

/**
 * A watch party or a jam: its kind, its host and the timeline every following member plays.
 *
 * The queue's items, the participants, invitations, bars and join requests are aggregates of
 * their own that refer to the party.
 */
final class SyncedPartySession
{
    private function __construct(
        private SyncedPartySessionState $state,
    ) {
    }

    public static function create(
        Uuid $hostUserId,
        PartyKind $kind,
        int $maxMembers = 10,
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
     * Makes the item the timeline's current item, stopped at its start.
     */
    public function cue(PartyItem $item): void
    {
        if (!$item->getSessionId()->equals($this->state->id)) {
            throw new InvalidArgumentException('The item is queued in another party.');
        }

        $this->state->currentItemId = $item->getId();
        $this->state->playState = PlaybackState::Stopped;
        $this->state->anchorPosition = 0.0;
        $this->state->anchorAt = null;
        $this->state->updatedAt = new DateTimeImmutable();
    }

    /**
     * Start or resume playback at the given position.
     */
    public function startPlayback(?float $position = null): void
    {
        // Without a position, playback continues from where it is: the paused position, or the
        // running playhead when the party is already playing.
        $this->anchor($position ?? $this->getCurrentPosition());
        $this->state->playState = PlaybackState::Playing;
    }

    /**
     * Pause playback at the current position.
     */
    public function pausePlayback(): void
    {
        if ($this->state->playState === PlaybackState::Paused) {
            return;
        }

        if ($this->state->playState !== PlaybackState::Playing) {
            throw new RuntimeException('Cannot pause playback: session is not currently playing.');
        }

        $this->anchor($this->getCurrentPosition());
        $this->state->playState = PlaybackState::Paused;
    }

    /**
     * Seek to a position in the current item, keeping the play state.
     */
    public function seekTo(float $position): void
    {
        if ($position < 0.0) {
            throw new InvalidArgumentException('Seek position cannot be negative.');
        }

        $this->anchor($position);
    }

    /**
     * End the party: the timeline stops and nothing about the party falls due any more. The
     * party keeps the instant it first ended.
     */
    public function endSession(): void
    {
        $now = new DateTimeImmutable();
        $this->state->playState = PlaybackState::Stopped;
        $this->state->stateDeadlineKind = null;
        $this->state->stateDeadlineAt = null;
        $this->state->deadlineAt = null;
        $this->state->endedAt ??= $now;
        $this->state->updatedAt = $now;
    }

    /**
     * Transfer host role to another user.
     */
    public function transferHost(Uuid $newHostUserId): void
    {
        $this->state->hostUserId = $newHostUserId;
        $this->state->updatedAt = new DateTimeImmutable();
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
     * The current item's position now: the anchor position, plus the time since the anchor
     * instant while the party plays.
     */
    public function getCurrentPosition(): float
    {
        if ($this->state->playState !== PlaybackState::Playing || $this->state->anchorAt === null) {
            return $this->state->anchorPosition;
        }

        // Microsecond precision: whole seconds would truncate the position members follow.
        $elapsed = (float) new DateTimeImmutable()->format('U.u') - (float) $this->state->anchorAt->format('U.u');

        return $this->state->anchorPosition + $elapsed;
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

    /** Null once the host's account is deleted and before a new host takes over. */
    public function getHostUserId(): ?Uuid
    {
        return $this->state->hostUserId;
    }

    public function getMaxMembers(): int
    {
        return $this->state->maxMembers;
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

    private function anchor(float $position): void
    {
        $now = new DateTimeImmutable();
        $this->state->anchorPosition = $position;
        $this->state->anchorAt = $now;
        $this->state->updatedAt = $now;
    }
}
