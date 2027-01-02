<?php

declare(strict_types=1);

namespace App\Download\Domain\Repository;

use App\Download\Domain\Model\CancellationReason;
use App\Download\Domain\Model\DownloadGroup;
use App\Download\Domain\Model\DownloadLease;
use App\Download\Domain\Model\EncoderPin;
use App\Download\Domain\Model\EstimateResult;
use App\Download\Domain\Model\FailureReason;
use App\Download\Domain\Model\OfflineDownload;
use App\Download\Domain\Model\PauseReason;
use App\Download\Domain\Model\PreparationStage;
use App\Download\Domain\Model\QueueReason;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

/**
 * Every write after the insert is one statement fenced by the row's state and generation. A work
 * child's writes lock its one download row and no other row: no users or devices row, so an account
 * deletion that cascades into the download waits for the child instead of deadlocking with it.
 */
interface OfflineDownloadRepositoryInterface
{
    /** Inserts the download; uniq_offline_downloads_user_id_request_id refuses a member's second download under one request ID. */
    public function add(OfflineDownload $download): void;

    public function findByPublicId(PublicId $publicId): ?OfflineDownload;

    public function findById(Uuid $id): ?OfflineDownload;

    public function findByRequestId(Uuid $userId, string $requestId): ?OfflineDownload;

    /**
     * The member's downloads, newest first, to one device or to all of them. The IDs are UUIDv7, so
     * their order is the order of creation.
     *
     * @param ?DownloadGroup $group null for every download, in whichever state
     * @param ?Uuid $after the last download of the page before
     * @return list<OfflineDownload>
     */
    public function findOwnedBy(Uuid $userId, ?PublicId $devicePublicId = null, ?DownloadGroup $group = null, ?int $limit = null, ?Uuid $after = null): array;

    /** How many of the member's downloads, to one device or to all of them, are in DownloadGroup::Undelivered. */
    public function countUndelivered(Uuid $userId, ?PublicId $devicePublicId = null): int;

    /**
     * Every member's downloads, newest first, as administrators list them. The IDs are UUIDv7, so
     * their order is the order of creation.
     *
     * @param ?Uuid $after the last download of the page before
     * @return list<OfflineDownload>
     */
    public function findPageForAdmin(int $limit, ?Uuid $after = null): array;

    /** How many of the member's downloads are queued, preparing or paused. */
    public function countActive(Uuid $userId): int;

    /**
     * Each of the member's downloads that waits, with how many downloads a media worker takes
     * before it, itself included. A download waiting for a slot counts the paused downloads, then
     * the queued ones that wait for a slot, each in queue order; one waiting for storage counts the
     * downloads that wait for storage in queue order. An Original never waits.
     *
     * @return array<string, int> the position by the download's ID
     */
    public function queuePositions(Uuid $userId): array;

    /**
     * Serializes the member's download requests and retries until the transaction ends: the request
     * ID lookup, the active count and the insert. Requires an open transaction; taken before any
     * other download lock.
     */
    public function lockRequests(Uuid $userId): void;

    /**
     * Serializes storage admission across web requests and work children until the transaction
     * ends. Requires an open transaction; taken after the member's request lock and before any
     * download row lock.
     */
    public function lockAdmission(): void;

    /**
     * The bytes counted against the download storage limit: the reservations of the conversions
     * admitted to work, queued for a slot, preparing or paused, and the files of the ready and
     * fetched ones. An Original's file is the library's and counts for nothing.
     */
    public function storageInUse(): int;

    /** The reservations of the conversions admitted to work, a part of storageInUse(): the bytes their files and chunks may still grow to. */
    public function storageReserved(): int;

    /** @return list<int> the reservations, each once, of the downloads that wait for storage and were queued before this one */
    public function reservationsWaitingAhead(OfflineDownload $download): array;

    /** @return list<PublicId> up to the limit of the downloads that wait for storage, in queue order and without a lock */
    public function waitingForStorage(int $limit): array;

    /**
     * Locks up to the limit of the downloads that wait for storage FOR UPDATE in queue order,
     * skipping the ones another transaction holds, and returns them as locked. Requires an open
     * transaction.
     *
     * @return list<OfflineDownload>
     */
    public function lockWaitingForStorage(int $limit): array;

    /**
     * Locks the member's download FOR UPDATE and returns it as locked; null for another member's or
     * none. Requires an open transaction.
     */
    public function lockOwned(Uuid $userId, PublicId $publicId): ?OfflineDownload;

    /**
     * Locks any member's download FOR UPDATE and returns it as locked; null when none has the public
     * ID. Requires an open transaction.
     */
    public function lockByPublicId(PublicId $publicId): ?OfflineDownload;

    /**
     * The downloads a media worker may claim now, in the order they take slots: preparing ones
     * whose lease lapsed, then paused ones, then queued ones, each in queue order. A download of
     * the source file needs no encode, and one queued for storage waits for storage, so neither is
     * listed.
     *
     * @return list<Uuid>
     */
    public function claimable(int $limit): array;

    /**
     * Locks every download of the member FOR UPDATE in ID order and returns them as locked. Requires
     * an open transaction; account departure and revocation call it after their caller locked the
     * member's row.
     *
     * @return list<OfflineDownload>
     */
    public function lockOwnedBy(Uuid $userId): array;

    /**
     * Writes the state, stage, reason, progress, reservation, queue time, fetch time and purge time
     * the download holds, fenced by the generation it was read at; meant for a download the caller
     * locked.
     *
     * @return bool false when a claim came first or the download is gone
     */
    public function save(OfflineDownload $download): bool;

    /**
     * Claims an Original's checksum for the holder under the next generation and a lease of the
     * given length, fenced by the generation the download was read at: an Original being prepared
     * whose lease, if it has one, lapsed. One checksum runs at a time, so a live lease on any
     * Original's checksum refuses the claim.
     *
     * @return ?DownloadLease null when a checksum's lease is live or the download moved on
     */
    public function claimChecksum(OfflineDownload $download, string $holder, int $leaseSeconds): ?DownloadLease;

    /** The Original whose checksum waited longest; null while a checksum's lease is live or none waits. */
    public function nextChecksum(): ?Uuid;

    /**
     * Expires up to the limit of the fetched downloads whose grace period ended, skipping the ones
     * another transaction holds.
     *
     * @return int how many it expired
     */
    public function expireFetched(int $limit): int;

    /**
     * Releases up to the limit of the ready downloads no device fetched for the given days or
     * whose video was deleted, skipping the ones another transaction holds.
     *
     * @return int how many it released
     */
    public function releaseUnfetched(int $days, int $limit): int;

    /**
     * Locks FOR UPDATE SKIP LOCKED up to the limit of the downloads that hold a prepared file
     * (ready or fetched), with an ID after the given one when present, ordered by ID, and returns
     * them as locked. The purge re-evaluates their owner's access before releasing them. Requires
     * an open transaction.
     *
     * @return list<OfflineDownload>
     */
    public function lockHeldFilesAfter(?Uuid $afterId, int $limit): array;

    /**
     * Locks FOR UPDATE the downloads among these that ended and whose files no holder writes:
     * cancelled, failed, released or expired, with no live lease. Skips the ones another
     * transaction holds, such as a failed download a retry queues again. Requires an open
     * transaction.
     *
     * @param list<PublicId> $publicIds
     * @return list<PublicId>
     */
    public function lockEndedWithFiles(array $publicIds): array;

    /**
     * The downloads among these that exist.
     *
     * @param list<PublicId> $publicIds
     * @return list<PublicId>
     */
    public function existing(array $publicIds): array;

    /**
     * Claims a queued or paused download, or a preparing one whose lease lapsed, for the holder
     * under the next generation and a lease of the given length on the database clock. The download
     * becomes preparing and keeps the stage and progress it had. Taking over a lapsed lease counts
     * it; any other claim ends the count.
     *
     * @return ?DownloadLease null when the download is not claimable: another lease is live, it ended, or it is gone
     */
    public function claim(Uuid $downloadId, string $holder, int $leaseSeconds): ?DownloadLease;

    /**
     * Fails a preparing download whose lease lapsed as the given one in a row with `encode_failed`:
     * its work ended the child each time, and another claim would end the next one.
     *
     * @return bool false when the download may still be claimed or is not in work
     */
    public function failAbandoned(Uuid $downloadId, int $lapsedLeases): bool;

    /**
     * Extends the lease from now on the database clock. A renewal changes no column a member sees.
     *
     * @return bool false when the lease is no longer the download's: another claim, an end such as a
     *              cancellation, or a deleted download; the holder stops
     */
    public function renew(DownloadLease $lease, int $leaseSeconds): bool;

    /**
     * @param bool $advanced whether the stage comes after the one the claim found, which ends the count of lapsed leases
     *
     * @return bool false as for renew(), and the holder stops
     */
    public function recordProgress(DownloadLease $lease, PreparationStage $stage, int $percent, bool $advanced = false): bool;

    /** @return bool false as for renew(), and the holder stops */
    public function pinEncoder(DownloadLease $lease, EncoderPin $pin): bool;

    /**
     * Writes the measured estimate onto the download and reserves its storage.
     *
     * @return bool false as for renew(), and the holder stops
     */
    public function recordEstimate(DownloadLease $lease, EstimateResult $estimate, int $reservedBytes): bool;

    /**
     * Writes the measured estimate and the reservation it calls for, and ends the lease with the
     * download waiting for storage, or failed when the reservation alone exceeds the limit. One
     * statement, so the row's foreign keys are not checked again under its lock.
     *
     * @return bool false as for renew()
     */
    public function releaseForStorage(DownloadLease $lease, EstimateResult $estimate, int $reservedBytes, QueueReason|FailureReason $reason): bool;

    /**
     * Ends the lease with the state the reason belongs to: queued, paused, failed or cancelled.
     * The stage and progress stay, so a resume shows where the download was.
     *
     * @return bool false as for renew()
     */
    public function release(DownloadLease $lease, QueueReason|PauseReason|FailureReason|CancellationReason $reason): bool;

    /**
     * Ends the lease with the file prepared: the download becomes ready with its size and SHA-256.
     *
     * @return bool false as for renew()
     */
    public function complete(DownloadLease $lease, int $fileBytes, string $sha256): bool;
}
