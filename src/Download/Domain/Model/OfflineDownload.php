<?php

declare(strict_types=1);

namespace App\Download\Domain\Model;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use InvalidArgumentException;
use LogicException;

/**
 * A movie, episode or disc title that the server prepares as one plain media file for one of a
 * member's devices. A conversion waits in the global queue, is prepared on a video slot that live
 * playback does not need, and stays on the server until the device has fetched it. An Original is
 * the source file itself: it takes no slot and no storage, and is prepared by its checksum.
 *
 * A conversion's reservation is 2.2 times its estimated size, set once the size is known. It
 * counts against the download storage limit while the download is admitted: queued for a slot,
 * preparing or paused. One waiting for storage holds the reservation it waits for.
 *
 * A work child changes a preparing download only under its lease, which the repository fences by
 * the download's generation; the transitions here are the ones decided outside a lease.
 */
final class OfflineDownload
{
    private const float RESERVATION_FACTOR = 2.2;

    private function __construct(
        private OfflineDownloadState $state,
    ) {
    }

    /**
     * Queues a conversion that waits for a slot, or starts an Original's checksum.
     *
     * @param string $requestId the client's key for the request, unique per member, so a repeated request finds this download
     * @param ?EstimateResult $estimate a quality level's measured estimate, when one was fresh for its samples
     * @param array<string, mixed> $deviceCapabilities what the device declared, kept so a retry of a changed source is offered against the same device
     *
     * @throws InvalidArgumentException when the request ID is blank
     */
    public static function request(
        Uuid $userId,
        PublicId $devicePublicId,
        Uuid $videoId,
        DownloadSelection $selection,
        SourcePin $sourcePin,
        string $requestId,
        ?EstimateResult $estimate = null,
        array $deviceCapabilities = [],
    ): self {
        if (trim($requestId) === '') {
            throw new InvalidArgumentException('A download request carries the client\'s request ID.');
        }
        $now = new DateTimeImmutable();

        return new self(new OfflineDownloadState(
            id: new Uuid(),
            publicId: new PublicId(),
            userId: $userId,
            devicePublicId: $devicePublicId,
            videoId: $videoId,
            state: $selection->original ? DownloadState::Preparing : DownloadState::Queued,
            stage: $selection->original ? PreparationStage::Checksum : null,
            reason: $selection->original ? null : QueueReason::Slot,
            progressPercent: 0,
            selection: $selection,
            deviceCapabilities: $deviceCapabilities,
            encoderPin: null,
            sourcePin: $sourcePin,
            requestId: $requestId,
            estimate: $estimate,
            generation: 0,
            leaseHolder: null,
            leaseExpiresAt: null,
            transferGeneration: 0,
            reservedBytes: 0,
            fileBytes: null,
            sha256: null,
            queuedAt: $now,
            readyAt: null,
            fetchedAt: null,
            purgeAfter: null,
            createdAt: $now,
            updatedAt: $now,
        ));
    }

    /**
     * The storage a download reserves before its first audio or video encode, for its estimated size:
     * the file, and the chunks it holds until the join.
     */
    public static function reservationFor(int $estimatedBytes): int
    {
        return ceil(self::RESERVATION_FACTOR * $estimatedBytes) |> ByteCount::saturated(...);
    }

    /**
     * Reconstitute an OfflineDownload from persistence.
     *
     * This is intended for use by the repository layer only.
     */
    public static function reconstitute(OfflineDownloadState $state): self
    {
        return new self($state);
    }

    /**
     * Sets the reservation of a conversion whose estimated size is now known.
     *
     * @throws InvalidArgumentException when the size is not positive
     * @throws LogicException when the download is an Original, which reserves nothing, or is no longer in work
     */
    public function reserve(int $estimatedBytes): void
    {
        if ($estimatedBytes < 1) {
            throw new InvalidArgumentException('An estimated size is positive.');
        }
        if ($this->state->selection->original || !$this->state->state->isActive()) {
            throw new LogicException('Only a conversion in work reserves storage.');
        }
        $this->state->reservedBytes = self::reservationFor($estimatedBytes);
        $this->state->updatedAt = new DateTimeImmutable();
    }

    /**
     * A queued download waits for a slot once the storage holds its reservation, and for storage
     * until then.
     *
     * @return bool false when the download is not queued or already waits for that
     */
    public function waitFor(QueueReason $reason): bool
    {
        if ($this->state->state !== DownloadState::Queued || $this->state->reason === $reason) {
            return false;
        }
        $this->state->reason = $reason;
        $this->state->updatedAt = new DateTimeImmutable();

        return true;
    }

    /**
     * A queued download whose reservation alone exceeds the download storage limit fails. It keeps
     * the reservation, so a retry after the limit was raised is admitted again.
     *
     * @throws LogicException when the download is not queued
     */
    public function failForStorage(): void
    {
        if ($this->state->state !== DownloadState::Queued) {
            throw new LogicException('Only a queued download is refused its storage.');
        }
        $this->state->state = DownloadState::Failed;
        $this->state->reason = FailureReason::ServerStorageFull;
        $this->state->updatedAt = new DateTimeImmutable();
    }

    /**
     * The member deletes the download: one in work is cancelled, and so is a prepared file the
     * server keeps, which frees its storage. A running work child finds its lease gone.
     *
     * @return bool false when the download had already ended
     */
    public function cancel(): bool
    {
        $state = $this->state->state;
        if (!$state->isActive() && !$state->holdsFile()) {
            return false;
        }
        $this->state->state = DownloadState::Cancelled;
        $this->state->reason = CancellationReason::Member;
        $this->state->stage = null;
        $this->state->updatedAt = new DateTimeImmutable();

        return true;
    }

    /**
     * A failed conversion waits for a slot again at the back of the queue, under the pins it has; a
     * failed Original, which takes no slot, is prepared by its checksum again.
     *
     * @return bool false when the download did not fail
     */
    public function requeue(): bool
    {
        if ($this->state->state !== DownloadState::Failed) {
            return false;
        }
        $now = new DateTimeImmutable();
        $original = $this->state->selection->original;
        $this->state->state = $original ? DownloadState::Preparing : DownloadState::Queued;
        $this->state->reason = $original ? null : QueueReason::Slot;
        $this->state->stage = $original ? PreparationStage::Checksum : null;
        $this->state->progressPercent = 0;
        $this->state->queuedAt = $now;
        $this->state->updatedAt = $now;

        return true;
    }

    public function awaitsChecksum(): bool
    {
        return $this->state->selection->original
            && $this->state->state === DownloadState::Preparing
            && $this->state->stage === PreparationStage::Checksum;
    }

    /**
     * A device confirms it holds the prepared file: with the file's SHA-256 the download becomes
     * fetched, and the server keeps the file for the grace period from now, so a device that lost
     * it can fetch it again. A repeated confirmation keeps the grace period the first one started.
     *
     * @param string $sha256 the device's file's SHA-256 in hex, of either case
     * @param int $graceHours how long the server keeps the file after the fetch
     *
     * @throws InvalidArgumentException when the grace period is shorter than an hour
     */
    public function confirmFetch(string $sha256, int $graceHours): FetchConfirmation
    {
        if ($graceHours < 1) {
            throw new InvalidArgumentException('A grace period lasts at least an hour.');
        }
        $state = $this->state->state;
        if (!$state->holdsFile()) {
            return $state->isActive() || $state === DownloadState::Failed ? FetchConfirmation::NotReady : FetchConfirmation::Gone;
        }
        if ($this->state->sha256 === null || !hash_equals($this->state->sha256, strtolower($sha256))) {
            return FetchConfirmation::ChecksumMismatch;
        }
        if ($state === DownloadState::Fetched) {
            return FetchConfirmation::Repeated;
        }
        $now = new DateTimeImmutable();
        $this->state->state = DownloadState::Fetched;
        $this->state->fetchedAt = $now;
        $this->state->purgeAfter = $now->modify(sprintf('+%d hours', $graceHours));
        $this->state->updatedAt = $now;

        return FetchConfirmation::Confirmed;
    }

    /**
     * Ends the download for a member who may no longer have it: one not yet prepared is cancelled
     * with the reason, and a prepared file the server still keeps is released. Files already on the
     * device stay.
     *
     * @return bool false when the download had already ended
     */
    public function withdraw(CancellationReason $reason): bool
    {
        $state = $this->state->state;
        if (!$state->isActive() && !$state->holdsFile()) {
            return false;
        }
        $cancelling = $state->isActive();
        $this->state->state = $cancelling ? DownloadState::Cancelled : DownloadState::Released;
        $this->state->reason = $cancelling ? $reason : null;
        $this->state->stage = null;
        $this->state->updatedAt = new DateTimeImmutable();

        return true;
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

    public function getDevicePublicId(): PublicId
    {
        return $this->state->devicePublicId;
    }

    public function getVideoId(): ?Uuid
    {
        return $this->state->videoId;
    }

    public function getDownloadState(): DownloadState
    {
        return $this->state->state;
    }

    public function getStage(): ?PreparationStage
    {
        return $this->state->stage;
    }

    public function getReason(): QueueReason|PauseReason|FailureReason|CancellationReason|null
    {
        return $this->state->reason;
    }

    public function getProgressPercent(): int
    {
        return $this->state->progressPercent;
    }

    public function getSelection(): DownloadSelection
    {
        return $this->state->selection;
    }

    public function getEstimate(): ?EstimateResult
    {
        return $this->state->estimate;
    }

    /** The reservation a conversion counts against the download storage limit once admitted; 0 before its size is known. */
    public function getReservedBytes(): int
    {
        return $this->state->reservedBytes;
    }

    public function getGeneration(): int
    {
        return $this->state->generation;
    }

    public function getRequestId(): string
    {
        return $this->state->requestId;
    }

    public function getState(): OfflineDownloadState
    {
        return $this->state;
    }
}
