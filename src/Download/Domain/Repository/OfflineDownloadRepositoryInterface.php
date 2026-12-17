<?php

declare(strict_types=1);

namespace App\Download\Domain\Repository;

use App\Download\Domain\Model\CancellationReason;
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
     * Writes the state, stage and reason the download holds, fenced by the generation it was read
     * at; meant for a download the caller locked.
     *
     * @return bool false when a claim came first or the download is gone
     */
    public function save(OfflineDownload $download): bool;

    /**
     * Claims a queued or paused download, or a preparing one whose lease lapsed, for the holder
     * under the next generation and a lease of the given length on the database clock. The download
     * becomes preparing and keeps the stage and progress it had.
     *
     * @return ?DownloadLease null when the download is not claimable: another lease is live, it ended, or it is gone
     */
    public function claim(Uuid $downloadId, string $holder, int $leaseSeconds): ?DownloadLease;

    /**
     * Extends the lease from now on the database clock. A renewal changes no column a member sees.
     *
     * @return bool false when the lease is no longer the download's: another claim, an end such as a
     *              cancellation, or a deleted download; the holder stops
     */
    public function renew(DownloadLease $lease, int $leaseSeconds): bool;

    /** @return bool false as for renew(), and the holder stops */
    public function recordProgress(DownloadLease $lease, PreparationStage $stage, int $percent): bool;

    /** @return bool false as for renew(), and the holder stops */
    public function pinEncoder(DownloadLease $lease, EncoderPin $pin): bool;

    /**
     * Writes the measured estimate onto the download and reserves its storage.
     *
     * @return bool false as for renew(), and the holder stops
     */
    public function recordEstimate(DownloadLease $lease, EstimateResult $estimate, int $reservedBytes): bool;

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
