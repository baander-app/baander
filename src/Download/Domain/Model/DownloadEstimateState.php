<?php

declare(strict_types=1);

namespace App\Download\Domain\Model;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

/**
 * Internal state for the DownloadEstimate aggregate root.
 *
 * Only the aggregate root and its repository implementation use this class.
 */
final class DownloadEstimateState
{
    public function __construct(
        public readonly Uuid $id,
        public readonly PublicId $publicId,
        public readonly Uuid $userId,
        public readonly Uuid $videoId,
        public readonly string $sampleKey,
        public readonly string $cacheKey,
        public readonly EstimateRequest $request,
        public EstimateState $state,
        public FailureReason|CancellationReason|null $reason,
        public ?EstimateResult $result,
        public int $progressPercent,
        public int $generation,
        public ?string $leaseHolder,
        public ?DateTimeImmutable $leaseExpiresAt,
        public readonly DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
    ) {
    }
}
