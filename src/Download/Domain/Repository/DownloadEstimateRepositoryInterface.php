<?php

declare(strict_types=1);

namespace App\Download\Domain\Repository;

use App\Download\Domain\Model\CancellationReason;
use App\Download\Domain\Model\DownloadEstimate;
use App\Download\Domain\Model\EstimateLease;
use App\Download\Domain\Model\EstimateResult;
use App\Download\Domain\Model\FailureReason;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

/**
 * Every write after the insert is one statement fenced by the row's state and generation. A work
 * child's writes lock its one estimate row and no other.
 */
interface DownloadEstimateRepositoryInterface
{
    /** Inserts the estimate; uniq_download_estimates_user_id_cache_key refuses a member's second estimate under one cache key. */
    public function add(DownloadEstimate $estimate): void;

    /**
     * Keeps a result measured by a download's samples as the member's estimate under its cache key:
     * a new ready estimate, or the member's estimate under that key made ready, whose holder, if
     * any, stops. Keeps nothing once the member or the video is gone.
     */
    public function record(DownloadEstimate $measured): void;

    public function findByPublicId(PublicId $publicId): ?DownloadEstimate;

    public function findById(Uuid $id): ?DownloadEstimate;

    /**
     * The newest result any member's estimate measured under the sample key since the moment, and
     * under the cache key when one is named.
     */
    public function latestResult(string $sampleKey, ?string $cacheKey, DateTimeImmutable $since): ?EstimateResult;

    /**
     * The estimates among these that ended, ready, failed or cancelled, and were unchanged for the
     * given seconds: a measured result that replaced a running estimate ends it without its
     * holder, which stops at its next write.
     *
     * @param list<PublicId> $publicIds
     * @return list<PublicId>
     */
    public function settled(array $publicIds, int $quietSeconds): array;

    /**
     * The estimates among these that exist.
     *
     * @param list<PublicId> $publicIds
     * @return list<PublicId>
     */
    public function existing(array $publicIds): array;

    /**
     * Deletes up to the limit of the estimates that ended, ready, failed or cancelled, the given
     * number of days ago or earlier, skipping the ones another transaction holds.
     *
     * @return int how many it deleted
     */
    public function deleteEnded(int $days, int $limit): int;

    /**
     * The estimates a media worker may claim now, oldest first: running ones whose lease lapsed and
     * queued ones.
     *
     * @return list<Uuid>
     */
    public function claimable(int $limit): array;

    /** How many claimable estimates come before a queued one, plus one; null for one not queued. */
    public function position(DownloadEstimate $estimate): ?int;

    /**
     * Serializes the member's estimate requests until the transaction ends, so two requests do not
     * both find no estimate to replace. Requires an open transaction.
     */
    public function lockRequests(Uuid $userId): void;

    /**
     * Locks every estimate of the member FOR UPDATE in ID order and returns them as locked. Requires
     * an open transaction. A caller that locks the member's downloads too locks them first.
     *
     * @return list<DownloadEstimate>
     */
    public function lockOwnedBy(Uuid $userId): array;

    /**
     * Writes the state, reason, result and progress the estimate holds, fenced by the generation it
     * was read at; meant for an estimate the caller locked.
     *
     * @return bool false when a claim came first or the estimate is gone
     */
    public function save(DownloadEstimate $estimate): bool;

    /**
     * Claims a queued estimate, or a running one whose lease lapsed, for the holder under the next
     * generation and a lease of the given length on the database clock. Taking over a lapsed lease
     * counts it; a claim from the queue ends the count.
     *
     * @return ?EstimateLease null when the estimate is not claimable
     */
    public function claim(Uuid $estimateId, string $holder, int $leaseSeconds): ?EstimateLease;

    /**
     * Fails a running estimate whose lease lapsed as the given one in a row with `encode_failed`:
     * its work ended the child each time, and another claim would end the next one.
     *
     * @return bool false when the estimate may still be claimed or is not running
     */
    public function failAbandoned(Uuid $estimateId, int $lapsedLeases): bool;

    /** @return bool false when the lease is no longer the estimate's; the holder stops */
    public function renew(EstimateLease $lease, int $leaseSeconds): bool;

    /** @return bool false as for renew(), and the holder stops */
    public function recordProgress(EstimateLease $lease, int $percent): bool;

    /**
     * Ends the lease with the result measured: the estimate becomes ready.
     *
     * @return bool false as for renew()
     */
    public function complete(EstimateLease $lease, EstimateResult $result): bool;

    /**
     * Ends the lease: queued again without a reason, which keeps the finished samples for the next
     * claim, or failed or cancelled with it.
     *
     * @return bool false as for renew()
     */
    public function release(EstimateLease $lease, FailureReason|CancellationReason|null $reason): bool;
}
