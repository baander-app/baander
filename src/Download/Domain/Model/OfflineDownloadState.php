<?php

declare(strict_types=1);

namespace App\Download\Domain\Model;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

/**
 * Internal state for the OfflineDownload aggregate root.
 *
 * Only the aggregate root and its repository implementation use this class.
 */
final class OfflineDownloadState
{
    /**
     * @param ?Uuid $videoId null once the source video is deleted; a prepared file outlives it
     * @param array<string, mixed> $deviceCapabilities what the device declared when it asked for the download, as DownloadDevice reads it
     * @param ?EstimateResult $estimate the measured estimate of a quality-level download, once its samples ran
     */
    public function __construct(
        public readonly Uuid $id,
        public readonly PublicId $publicId,
        public readonly Uuid $userId,
        public readonly PublicId $devicePublicId,
        public ?Uuid $videoId,
        public DownloadState $state,
        public ?PreparationStage $stage,
        public QueueReason|PauseReason|FailureReason|CancellationReason|null $reason,
        public int $progressPercent,
        public readonly DownloadSelection $selection,
        public readonly array $deviceCapabilities,
        public ?EncoderPin $encoderPin,
        public readonly SourcePin $sourcePin,
        public readonly string $requestId,
        public ?EstimateResult $estimate,
        public int $generation,
        public ?string $leaseHolder,
        public ?DateTimeImmutable $leaseExpiresAt,
        public int $transferGeneration,
        public int $reservedBytes,
        public ?int $fileBytes,
        public ?string $sha256,
        public DateTimeImmutable $queuedAt,
        public ?DateTimeImmutable $readyAt,
        public ?DateTimeImmutable $fetchedAt,
        public ?DateTimeImmutable $purgeAfter,
        public readonly DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
    ) {
    }
}
