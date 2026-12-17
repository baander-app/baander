<?php

declare(strict_types=1);

namespace App\Download\Domain\Model;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * A member's measured size and quality estimate for one selection of one source, which the cache
 * key names. It runs as download work, under a lease like a download's.
 */
final class DownloadEstimate
{
    private function __construct(
        private DownloadEstimateState $state,
    ) {
    }

    /** @throws InvalidArgumentException when the cache key is blank */
    public static function request(Uuid $userId, string $cacheKey): self
    {
        if (trim($cacheKey) === '') {
            throw new InvalidArgumentException('An estimate names its cache key.');
        }
        $now = new DateTimeImmutable();

        return new self(new DownloadEstimateState(
            id: new Uuid(),
            publicId: new PublicId(),
            userId: $userId,
            cacheKey: $cacheKey,
            state: EstimateState::Queued,
            reason: null,
            result: null,
            generation: 0,
            leaseHolder: null,
            leaseExpiresAt: null,
            createdAt: $now,
            updatedAt: $now,
        ));
    }

    /**
     * Reconstitute a DownloadEstimate from persistence.
     *
     * This is intended for use by the repository layer only.
     */
    public static function reconstitute(DownloadEstimateState $state): self
    {
        return new self($state);
    }

    /** @return bool false when the estimate had already ended */
    public function cancel(CancellationReason $reason): bool
    {
        if ($this->state->state !== EstimateState::Queued && $this->state->state !== EstimateState::Running) {
            return false;
        }
        $this->state->state = EstimateState::Cancelled;
        $this->state->reason = $reason;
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

    public function getCacheKey(): string
    {
        return $this->state->cacheKey;
    }

    public function getEstimateState(): EstimateState
    {
        return $this->state->state;
    }

    public function getReason(): FailureReason|CancellationReason|null
    {
        return $this->state->reason;
    }

    public function getResult(): ?EstimateResult
    {
        return $this->state->result;
    }

    public function getState(): DownloadEstimateState
    {
        return $this->state;
    }
}
