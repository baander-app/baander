<?php

declare(strict_types=1);

namespace App\Session\Domain\Model\ListeningSession;

use App\Shared\Domain\Model\Uuid;
use App\Shared\Domain\Model\PublicId;
use DateTimeImmutable;
use App\Session\Domain\Model\Playback\PlaybackMedia;
use App\Session\Domain\Model\Playback\PlaybackState;
use App\Session\Domain\Model\Playback\ObservedPlaybackState;
use InvalidArgumentException;

final class ListeningSession
{
    private function __construct(
        private ListeningSessionState $state,
    ) {}

    /**
     * Create a new ListeningSession.
     * @param array<array-key, mixed> $queue
     */
    public static function create(
        Uuid $userId,
        array $queue,
        int $currentTrackIndex,
        float $position,
    ): self {
        if ($currentTrackIndex < 0) {
            throw new InvalidArgumentException('Current track index cannot be negative.');
        }

        if ($position < 0.0) {
            throw new InvalidArgumentException('Position cannot be negative.');
        }

        $now = new DateTimeImmutable();

        $session = new self(new ListeningSessionState(
            id: new Uuid(),
            publicId: new PublicId(),
            userId: $userId,
            activeDeviceId: null,
            queue: $queue,
            currentTrackIndex: $currentTrackIndex,
            position: $position,
            playbackState: 'stopped',
            createdAt: $now,
            updatedAt: $now,
            lastUsedAt: null,
        ));

        return $session;
    }

    /**
     * Reconstitute a ListeningSession from persistence.
     *
     * This is intended for use by the repository layer only.
     */
    public static function reconstitute(ListeningSessionState $state): self
    {
        return new self($state);
    }









    /**
     * Mark the session as recently used, updating the lastUsedAt timestamp.
     */
    public function markUsed(): void
    {
        $now = new DateTimeImmutable();
        $this->state->lastUsedAt = $now;
        $this->state->updatedAt = $now;
    }



    /** @param list<string>|null $queue */
    public function control(
        string $action,
        ?PlaybackMedia $media,
        ?array $queue,
        ?int $index,
        ?float $position,
        ?PlaybackState $desired,
        ?float $volume = null,
    ): void {
        if (!in_array($action, ['load', 'play', 'pause', 'seek', 'stop', 'volume', 'queue', 'subtitle'], true)) {
            throw new InvalidArgumentException('Invalid playback action.');
        }
        if ($action === 'subtitle' && (
            $media === null || $media->kind !== 'video' || !$media->matches($this->state->media)
            || $media->selectedSubtitleKey === null || $queue !== null || $index !== null
            || $position !== null || $desired !== null || $volume !== null
        )) {
            throw new InvalidArgumentException('Subtitle controls require the current video and cannot change playback.');
        }
        if ($action === 'volume') {
            if ($volume === null || !is_finite($volume) || $volume < 0 || $volume > 1) {
                throw new InvalidArgumentException('Volume must be finite and between zero and one.');
            }
            if ($media !== null || $queue !== null || $index !== null || $position !== null || $desired !== null) {
                throw new InvalidArgumentException('Volume commands cannot change media, queue, position or playback state.');
            }
            $this->advanceRevision();
            return;
        }
        if ($volume !== null) {
            throw new InvalidArgumentException('Volume requires the volume action.');
        }
        if ($action !== 'load' && $desired !== null) {
            throw new InvalidArgumentException('Only loading media may supply a desired playback state.');
        }
        if ($action === 'queue' && ($media !== null || $position !== null || $queue === null || $index === null)) {
            throw new InvalidArgumentException('Queue edits require a queue and cursor and cannot change media or position.');
        }
        if ($action === 'stop'
            && ($media !== null || $queue !== null || $index !== null || $position !== null)
        ) {
            throw new InvalidArgumentException('Stop retains the current media, queue and cursor.');
        }
        $nextQueue = $queue ?? $this->state->queue;
        $nextIndex = $index ?? $this->state->currentTrackIndex;
        if ($nextIndex < 0 || ($nextQueue === [] ? $nextIndex !== 0 : $nextIndex >= count($nextQueue))) {
            throw new InvalidArgumentException('The queue cursor must refer to an existing queue item.');
        }
        foreach ($nextQueue as $id) {
            PublicId::fromString($id);
        }
        if ($position !== null && (!is_finite($position) || $position < 0)) {
            throw new InvalidArgumentException('Position must be finite and nonnegative.');
        }
        $this->state->queue = $nextQueue;
        $this->state->currentTrackIndex = $nextIndex;
        if ($media !== null) {
            if ($action === 'load' && $position === null && !$media->matches($this->state->media)) {
                // The session has one cursor and no resume position per media, so other media starts at zero.
                $position = 0.0;
            }
            if ($media->matches($this->state->media)
                && ($action !== 'load' || ($this->state->activeIncarnationId !== null && $this->state->desiredState !== PlaybackState::Stopped))
                && $media->viewing?->toArray() === $this->state->media?->viewing?->toArray()
                && $media->selectedSubtitleKey === null && $this->state->media?->selectedSubtitleKey !== null
            ) {
                $media = new PlaybackMedia(
                    $media->kind,
                    $media->publicId,
                    $media->viewing,
                    $this->state->media->selectedSubtitleKey,
                    $this->state->media->selectedSubtitleRevision,
                    $this->state->media->subtitleOffsetMs,
                );
            }
            $this->state->media = $media;
        }
        if ($position !== null) {
            $this->state->position = $position;
        }
        $this->state->desiredState = $desired ?? match ($action) {
            'play' => PlaybackState::Playing,
            'pause' => PlaybackState::Paused,
            'stop' => PlaybackState::Stopped,
            default => $this->state->desiredState,
        };
        $this->advanceRevision();
    }

    public function selectDestination(Uuid $destinationId): void
    {
        $this->state->selectedDestinationId = $destinationId;
        $this->advanceRevision();
    }

    public function confirmQuiescence(float $position): void
    {
        if (!is_finite($position) || $position < 0) {
            throw new InvalidArgumentException('Invalid source cursor.');
        }
        $this->state->position = $position;
        $this->state->desiredState = PlaybackState::Paused;
        $this->state->observedState = ObservedPlaybackState::Paused;
    }

    /**
     * The target of a transfer has started a title that the request brought. Its destination, state and
     * position follow with the commit.
     *
     * @param list<string> $queue
     */
    public function takeTitle(PlaybackMedia $media, array $queue, int $index): void
    {
        $this->state->media = $media;
        $this->state->queue = $queue;
        $this->state->currentTrackIndex = $index;
        $this->beginViewing();
    }

    public function commitDestination(Uuid $incarnationId, Uuid $destinationId, PlaybackState $desired, float $position): void
    {
        $this->state->activeIncarnationId = $incarnationId;
        $this->state->selectedDestinationId = $destinationId;
        $this->state->desiredState = $desired;
        $this->state->observedState = ObservedPlaybackState::from($desired->value);
        $this->state->position = $position;
    }

    public function recoverLocalRunner(
        ?PlaybackMedia $checkpointMedia,
        int $checkpointIndex,
        int $checkpointRevision,
        float $checkpointPosition,
        bool $releaseRunner,
        bool $sourceStopped,
    ): void {
        if (!is_finite($checkpointPosition) || $checkpointPosition < 0 || $checkpointIndex < 0 || $checkpointRevision < 0) {
            throw new InvalidArgumentException('Invalid local recovery checkpoint.');
        }
        if ($releaseRunner && $checkpointRevision === $this->state->revision
            && $checkpointIndex === $this->state->currentTrackIndex
            && ($checkpointMedia?->matches($this->state->media) ?? $this->state->media === null)) {
            $this->state->position = $checkpointPosition;
        }
        $this->releaseGoneIncarnation($releaseRunner, $sourceStopped);
    }

    /**
     * An incarnation the session named has gone and will not answer again. The session pauses at the
     * cursor it last recorded. It loses its runner, unless a transfer the gone incarnation was the
     * target of falls back to its source; that source stays the runner and is unknown until it is
     * known to have stopped.
     */
    public function releaseGoneIncarnation(bool $releaseRunner, bool $sourceStopped): void
    {
        if ($releaseRunner) {
            $this->state->activeIncarnationId = null;
            $this->state->selectedDestinationId = null;
        }
        $this->state->desiredState = PlaybackState::Paused;
        $this->state->observedState = $sourceStopped ? ObservedPlaybackState::Paused : ObservedPlaybackState::Unknown;
        $this->advanceRevision();
    }

    /**
     * A transfer failed and would fall back to a runner that is recorded gone and stopped. Nothing is
     * left that could be playing, so the session continues without an executor where it stands, and a
     * state the transfer left unknown is settled as paused. The step that failed the transfer already
     * advanced the revision.
     */
    public function releaseSilentRunner(): void
    {
        $this->state->activeIncarnationId = null;
        $this->state->selectedDestinationId = null;
        if ($this->state->observedState === ObservedPlaybackState::Unknown) {
            $this->state->desiredState = PlaybackState::Paused;
            $this->state->observedState = ObservedPlaybackState::Paused;
        }
    }

    /**
     * The page that runs playback registered again, so its new incarnation is the runner. Nothing
     * else changes, the revision included: the page never stopped answering for its players.
     */
    public function succeedRunner(Uuid $successor): void
    {
        $this->state->activeIncarnationId = $successor;
    }

    /** The active runner has reported that it stopped at the given cursor, so the session keeps the
     *  cursor and continues without an executor until a later control starts one. */
    public function releaseStoppedRunner(float $position): void
    {
        $this->observePlayback(ObservedPlaybackState::Paused, $position);
        $this->state->desiredState = PlaybackState::Paused;
        $this->releaseConfirmedPausedRunner();
    }

    public function retainUncertainRunner(): void
    {
        $this->state->desiredState = PlaybackState::Paused;
        $this->state->observedState = ObservedPlaybackState::Unknown;
    }

    /** A control its confirmed idle runner cannot have acted on changes nothing there, so the session
     *  wants the confirmed state again and keeps its runner. */
    public function settleUnansweredControl(): void
    {
        $this->state->desiredState = match ($this->state->observedState) {
            ObservedPlaybackState::Stopped => PlaybackState::Stopped,
            ObservedPlaybackState::Paused => PlaybackState::Paused,
            default => throw new \DomainException('Only a confirmed idle runner can leave a control unanswered.'),
        };
        $this->advanceRevision();
    }

    public function releaseConfirmedPausedRunner(): void
    {
        if ($this->state->desiredState !== PlaybackState::Paused || $this->state->observedState !== ObservedPlaybackState::Paused) {
            throw new \DomainException('Only confirmed paused execution can release its runner.');
        }
        $this->releaseRunner();
    }

    /** A runner that confirmed its stop and has since gone leaves the session stopped at its cursor,
     *  without an executor, so another destination can start playback. */
    public function releaseConfirmedStoppedRunner(): void
    {
        if ($this->state->desiredState !== PlaybackState::Stopped || $this->state->observedState !== ObservedPlaybackState::Stopped) {
            throw new \DomainException('Only confirmed stopped execution can release its runner.');
        }
        $this->releaseRunner();
    }

    private function releaseRunner(): void
    {
        $this->state->activeIncarnationId = null;
        $this->state->selectedDestinationId = null;
        $this->advanceRevision();
    }

    public function restoreSelection(?Uuid $destinationId): void
    {
        $this->state->selectedDestinationId = $destinationId;
    }

    public function observePlayback(ObservedPlaybackState $observed, float $position): void
    {
        if (!is_finite($position) || $position < 0) {
            throw new InvalidArgumentException('Invalid observed cursor.');
        }
        $this->state->observedState = $observed;
        $this->state->position = $position;
    }

    public function confirmControl(bool $rejected, ?float $position): void
    {
        $this->observePlayback($rejected ? ObservedPlaybackState::Unknown : ObservedPlaybackState::from($this->state->desiredState->value), $position ?? $this->state->position);
    }

    public function advanceRevision(): void
    {
        ++$this->state->revision;
        $this->state->playbackState = $this->state->desiredState->value;
        $this->markUsed();
    }

    public function revision(): int
    {
        return $this->state->revision;
    }

    public function clearStoppedVideo(): void
    {
        if ($this->state->media?->kind !== 'video' || $this->state->desiredState !== PlaybackState::Stopped
            || $this->state->observedState !== ObservedPlaybackState::Stopped) {
            throw new \DomainException('Only a confirmed stopped video may discard its transient selection.');
        }
        $this->state->media = null;
        // What remains is the music queue, and the cursor was the video's.
        $this->state->position = 0.0;
        $this->state->viewingGeneration = null;
        $this->state->previousViewingGeneration = null;
        $this->state->autoplayCancelled = false;
    }

    public function beginViewing(bool $advanced = false): void
    {
        $this->state->previousViewingGeneration = $advanced ? $this->state->viewingGeneration : null;
        $this->state->viewingGeneration = new Uuid();
        $this->state->autoplayCancelled = false;
    }

    public function cancelAutoplay(): void
    {
        $this->state->autoplayCancelled = true;
    }

    /** @return array{generation:?string,cancelled:bool,previousGeneration:?string} */
    public function viewing(): array
    {
        return [
            'generation' => $this->state->viewingGeneration?->toString(),
            'cancelled' => $this->state->autoplayCancelled,
            'previousGeneration' => $this->state->previousViewingGeneration?->toString(),
        ];
    }

    public function media(): ?PlaybackMedia
    {
        return $this->state->media;
    }
    public function desiredState(): PlaybackState
    {
        return $this->state->desiredState;
    }
    public function observedState(): ObservedPlaybackState
    {
        return $this->state->observedState;
    }
    public function selectedDestinationId(): ?Uuid
    {
        return $this->state->selectedDestinationId;
    }
    public function activeIncarnationId(): ?Uuid
    {
        return $this->state->activeIncarnationId;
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

    public function getActiveDeviceId(): ?Uuid
    {
        return $this->state->activeDeviceId;
    }

    /**
     * @return array<array-key, mixed>
     */
    public function getQueue(): array
    {
        return $this->state->queue;
    }

    public function getCurrentTrackIndex(): int
    {
        return $this->state->currentTrackIndex;
    }

    public function getPosition(): float
    {
        return $this->state->position;
    }

    public function getPlaybackState(): string
    {
        return $this->state->playbackState;
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->state->createdAt;
    }

    public function getUpdatedAt(): DateTimeImmutable
    {
        return $this->state->updatedAt;
    }

    public function getLastUsedAt(): ?DateTimeImmutable
    {
        return $this->state->lastUsedAt;
    }

    public function getState(): ListeningSessionState
    {
        return $this->state;
    }
}
