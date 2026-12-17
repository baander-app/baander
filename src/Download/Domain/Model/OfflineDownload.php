<?php

declare(strict_types=1);

namespace App\Download\Domain\Model;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * A movie, episode or disc title that the server prepares as one plain media file for one of a
 * member's devices. It waits in the global queue, is prepared on a video slot that live playback
 * does not need, and stays on the server until the device has fetched it.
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
     * Queues a download that waits for a slot.
     *
     * @param string $requestId the client's key for the request, unique per member, so a repeated request finds this download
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
            state: DownloadState::Queued,
            stage: null,
            reason: QueueReason::Slot,
            progressPercent: 0,
            selection: $selection,
            encoderPin: null,
            sourcePin: $sourcePin,
            requestId: $requestId,
            estimate: null,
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
        return (int) ceil(self::RESERVATION_FACTOR * $estimatedBytes);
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
