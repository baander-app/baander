<?php

declare(strict_types=1);

namespace App\Download\Domain\Model;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * A member's measured size and quality estimate for one quality-level selection of one source. The
 * sample key names what the samples measure: the source, the selection and what encodes it; the
 * cache key adds the VMAF model that scores them. It runs as download work, under a lease like a
 * download's, and a measured result answers the same selection for FRESH_DAYS.
 */
final class DownloadEstimate
{
    public const int FRESH_DAYS = 30;

    private function __construct(
        private DownloadEstimateState $state,
    ) {
    }

    /**
     * An estimate that waits for a slot to measure the request.
     *
     * @throws InvalidArgumentException when a key is blank
     */
    public static function request(Uuid $userId, Uuid $videoId, string $sampleKey, string $cacheKey, EstimateRequest $request): self
    {
        return self::create($userId, $videoId, $sampleKey, $cacheKey, $request, null);
    }

    /**
     * An estimate answered by a result measured for the same selection.
     *
     * @throws InvalidArgumentException when a key is blank
     */
    public static function measured(Uuid $userId, Uuid $videoId, string $sampleKey, string $cacheKey, EstimateRequest $request, EstimateResult $result): self
    {
        return self::create($userId, $videoId, $sampleKey, $cacheKey, $request, $result);
    }

    private static function create(Uuid $userId, Uuid $videoId, string $sampleKey, string $cacheKey, EstimateRequest $request, ?EstimateResult $result): self
    {
        if (trim($sampleKey) === '' || trim($cacheKey) === '') {
            throw new InvalidArgumentException('An estimate names its sample and cache keys.');
        }
        $now = new DateTimeImmutable();

        return new self(new DownloadEstimateState(
            id: new Uuid(),
            publicId: new PublicId(),
            userId: $userId,
            videoId: $videoId,
            sampleKey: $sampleKey,
            cacheKey: $cacheKey,
            request: $request,
            state: $result === null ? EstimateState::Queued : EstimateState::Ready,
            reason: null,
            result: $result,
            progressPercent: $result === null ? 0 : 100,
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
        if (!$this->isPending()) {
            return false;
        }
        $this->state->state = EstimateState::Cancelled;
        $this->state->reason = $reason;
        $this->state->updatedAt = new DateTimeImmutable();

        return true;
    }

    /**
     * Measures an ended estimate again: one that failed, was cancelled or whose result is no longer fresh.
     *
     * @return bool false when the estimate waits, runs or holds a fresh result
     */
    public function requeue(DateTimeImmutable $now): bool
    {
        if ($this->isPending() || $this->isFresh($now)) {
            return false;
        }
        $this->state->state = EstimateState::Queued;
        $this->state->reason = null;
        $this->state->result = null;
        $this->state->progressPercent = 0;
        $this->state->updatedAt = $now;

        return true;
    }

    /**
     * Answers an ended estimate with a result measured for the same cache key.
     *
     * @return bool false when the estimate waits, runs or holds a fresh result
     */
    public function answer(EstimateResult $result, DateTimeImmutable $now): bool
    {
        if (!$this->requeue($now)) {
            return false;
        }
        $this->state->state = EstimateState::Ready;
        $this->state->result = $result;
        $this->state->progressPercent = 100;

        return true;
    }

    public function isPending(): bool
    {
        return $this->state->state === EstimateState::Queued || $this->state->state === EstimateState::Running;
    }

    public function isFresh(DateTimeImmutable $now): bool
    {
        return $this->state->state === EstimateState::Ready && $this->state->updatedAt > self::freshSince($now);
    }

    public static function freshSince(DateTimeImmutable $now): DateTimeImmutable
    {
        return $now->modify(sprintf('-%d days', self::FRESH_DAYS));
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

    public function getVideoId(): Uuid
    {
        return $this->state->videoId;
    }

    public function getSampleKey(): string
    {
        return $this->state->sampleKey;
    }

    public function getCacheKey(): string
    {
        return $this->state->cacheKey;
    }

    public function getRequest(): EstimateRequest
    {
        return $this->state->request;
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

    public function getProgressPercent(): int
    {
        return $this->state->progressPercent;
    }

    public function getState(): DownloadEstimateState
    {
        return $this->state;
    }
}
