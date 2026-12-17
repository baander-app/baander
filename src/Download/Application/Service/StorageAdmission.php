<?php

declare(strict_types=1);

namespace App\Download\Application\Service;

use App\Download\Application\Port\DownloadStorageSpaceInterface;
use App\Download\Application\Settings\DownloadSettingDefinitions;
use App\Download\Domain\Model\DownloadLease;
use App\Download\Domain\Model\EstimateResult;
use App\Download\Domain\Model\FailureReason;
use App\Download\Domain\Model\OfflineDownload;
use App\Download\Domain\Model\QueueReason;
use App\Download\Domain\Repository\OfflineDownloadRepositoryInterface;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Application\Port\TransactionPortInterface;

/**
 * Admits a conversion to work once the download storage limit and the file system hold its
 * reservation, in queue order: a download waits for storage while one queued before it does. A
 * reservation the limit alone cannot hold fails the download, and a lowered limit removes nothing.
 *
 * A size not yet measured reserves nothing: a quality level without an estimate is admitted, and
 * its work child admits it again with the reservation its samples call for. Every decision holds
 * the admission lock. The downloads waiting for storage are admitted again in a transaction of
 * their own, before a request decides and after a cancellation frees storage, so no transaction
 * that inserts a download, and so checks its foreign keys, holds another download's row.
 */
final readonly class StorageAdmission
{
    private const int BYTES_PER_GB = 1024 ** 3;

    /** How many waiting downloads one pass admits at most. */
    private const int READMISSION_BATCH = 50;

    public function __construct(
        private OfflineDownloadRepositoryInterface $downloads,
        private SystemSettingsPortInterface $settings,
        private DownloadStorageSpaceInterface $space,
        private TransactionPortInterface $transaction,
    ) {
    }

    /**
     * What a reservation waits for: a slot when it is admitted, or storage while the limit, the
     * file system or a download queued before it holds it back; the failure when the limit alone
     * cannot hold it.
     *
     * @param int $reservation 0 for a size not yet measured
     * @param ?int $freeBytes null when the file system could not be read, which holds nothing back
     */
    public static function verdict(int $reservation, int $limit, int $inUse, ?int $freeBytes, bool $queueAhead): QueueReason|FailureReason
    {
        return match (true) {
            $reservation > $limit => FailureReason::ServerStorageFull,
            $queueAhead => QueueReason::Storage,
            $reservation === 0 => QueueReason::Slot,
            $inUse + $reservation > $limit, $freeBytes !== null && $freeBytes < $reservation => QueueReason::Storage,
            default => QueueReason::Slot,
        };
    }

    /**
     * Decides what a queued conversion waits for, inside the caller's transaction, which has taken
     * the member's request lock and holds no download row.
     */
    public function admit(OfflineDownload $download): void
    {
        $this->downloads->lockAdmission();
        self::apply($download, $this->verdictFor($download->getReservedBytes(), $this->downloads->waitsForStorageAhead($download)));
    }

    /**
     * Admits a download its work child measured, with the reservation its estimate calls for, and
     * writes the estimate. A download the storage does not hold yet waits for storage, or fails,
     * and the child stops.
     *
     * @return bool false when the download no longer runs under the lease
     */
    public function admitMeasured(DownloadLease $lease, OfflineDownload $download, EstimateResult $estimate): bool
    {
        $this->readmit();
        $reservation = OfflineDownload::reservationFor($estimate->estimatedBytes);

        return $this->transaction->run(function () use ($lease, $download, $estimate, $reservation): bool {
            $this->downloads->lockAdmission();
            $verdict = $this->verdictFor($reservation, $this->downloads->waitsForStorageAhead($download));
            if ($verdict === QueueReason::Slot) {
                return $this->downloads->recordEstimate($lease, $estimate, $reservation);
            }
            $this->downloads->releaseForStorage($lease, $estimate, $reservation, $verdict);

            return false;
        });
    }

    /**
     * Admits the downloads waiting for storage that it now holds, oldest first, and stops at the
     * first it does not hold. Runs in a transaction of its own; the storage in use is read once
     * and grows by each reservation it admits.
     */
    public function readmit(): void
    {
        $this->transaction->run(function (): void {
            $this->downloads->lockAdmission();
            $limit = $this->limit();
            $inUse = $this->downloads->storageInUse();
            $free = $this->space->freeBytes();
            foreach ($this->downloads->lockWaitingForStorage(self::READMISSION_BATCH) as $waiting) {
                $verdict = self::verdict($waiting->getReservedBytes(), $limit, $inUse, $free, false);
                if ($verdict === QueueReason::Storage) {
                    return;
                }
                self::apply($waiting, $verdict);
                $this->downloads->save($waiting);
                if ($verdict === QueueReason::Slot) {
                    $inUse += $waiting->getReservedBytes();
                }
            }
        });
    }

    private function verdictFor(int $reservation, bool $queueAhead): QueueReason|FailureReason
    {
        return self::verdict($reservation, $this->limit(), $this->downloads->storageInUse(), $this->space->freeBytes(), $queueAhead);
    }

    private function limit(): int
    {
        return (int) $this->settings->get(DownloadSettingDefinitions::STORAGE_LIMIT_GB) * self::BYTES_PER_GB;
    }

    private static function apply(OfflineDownload $download, QueueReason|FailureReason $verdict): void
    {
        if ($verdict instanceof FailureReason) {
            $download->failForStorage();
        } else {
            $download->waitFor($verdict);
        }
    }
}
