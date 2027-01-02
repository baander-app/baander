<?php

declare(strict_types=1);

namespace App\Download\Application\Service;

use App\Download\Application\DTO\StorageRoom;
use App\Download\Application\Port\DownloadFilesInterface;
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
 * reservation, in queue order: a download waits for storage while one queued before it does, unless
 * the file system could not hold that one even with every other download gone. A reservation the
 * limit alone cannot hold fails the download, and a lowered limit removes nothing.
 * The free space also holds the reservations of the conversions in work, and of the download's own
 * only what its work has not written yet.
 *
 * A size not yet measured reserves nothing: a quality level without an estimate is admitted while
 * the file system has room for its samples, and its work child admits it again with the
 * reservation they call for. A download whose encode filled the file system waits for storage with
 * its work, and only the end of another download, a request or the purge decides about it again.
 *
 * Every decision holds the admission lock. The downloads waiting for storage are admitted again in
 * a transaction of their own, before a request decides and after a cancellation frees storage, so
 * no transaction that inserts a download, and so checks its foreign keys, holds another download's
 * row. Every request for a download waits for the lock, so the directories are measured before it is
 * taken. What a running conversion writes meanwhile is missing from that.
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
        private DownloadFilesInterface $files,
        private TransactionPortInterface $transaction,
    ) {
    }

    /**
     * Decides what a queued conversion waits for, inside the caller's transaction, which has taken
     * the member's request lock and holds no download row.
     *
     * @param ?int $stored what readmit() answered before that transaction
     */
    public function admit(OfflineDownload $download, ?int $stored): void
    {
        $kept = $this->files->downloadBytes($download->getPublicId());
        $this->downloads->lockAdmission();
        self::apply($download, $this->verdict($download, $download->getReservedBytes(), $kept, $stored));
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
        $stored = $this->readmit();
        $kept = $this->files->downloadBytes($download->getPublicId());
        $reservation = OfflineDownload::reservationFor($estimate->estimatedBytes);

        return $this->transaction->run(function () use ($lease, $download, $estimate, $reservation, $kept, $stored): bool {
            $this->downloads->lockAdmission();
            $verdict = $this->verdict($download, $reservation, $kept, $stored);
            if ($verdict === QueueReason::Slot) {
                return $this->downloads->recordEstimate($lease, $estimate, $reservation);
            }
            $this->downloads->releaseForStorage($lease, $estimate, $reservation, $verdict);

            return false;
        });
    }

    /**
     * Admits the downloads waiting for storage that it now holds, oldest first, and stops at the
     * first it does not hold but could. Runs in a transaction of its own; the room is read once and
     * shrinks by each reservation it admits.
     *
     * @return ?int the bytes the download storage holds, or null when no download waited for storage
     */
    public function readmit(): ?int
    {
        $kept = [];
        foreach ($this->downloads->waitingForStorage(self::READMISSION_BATCH) as $id) {
            $kept[$id->toString()] = $this->files->downloadBytes($id);
        }
        $stored = $kept === [] ? null : $this->files->storedBytes();
        $this->transaction->run(function () use ($kept, &$stored): void {
            $this->downloads->lockAdmission();
            $room = $this->room();
            foreach ($this->downloads->lockWaitingForStorage(self::READMISSION_BATCH) as $waiting) {
                // A download that began to wait since the measurement is measured here.
                $bytes = $kept[$waiting->getPublicId()->toString()] ?? $this->files->downloadBytes($waiting->getPublicId());
                $verdict = $room->verdict($waiting->getReservedBytes(), $bytes, false);
                if ($verdict === QueueReason::Storage) {
                    if ($room->couldHold($waiting->getReservedBytes(), $stored ??= $this->files->storedBytes())) {
                        return;
                    }
                    continue;
                }
                self::apply($waiting, $verdict);
                $this->downloads->save($waiting);
                if ($verdict === QueueReason::Slot) {
                    $room = $room->admitting($waiting->getReservedBytes());
                }
            }
        });

        return $stored;
    }

    /** The download storage limit in bytes. */
    public function limit(): int
    {
        return (int) $this->settings->get(DownloadSettingDefinitions::STORAGE_LIMIT_GB) * self::BYTES_PER_GB;
    }

    private function verdict(OfflineDownload $download, int $reservation, int $kept, ?int $stored): QueueReason|FailureReason
    {
        $room = $this->room();

        return $room->verdict($reservation, $kept, $this->heldBack($download, $room, $stored));
    }

    /** Whether a download queued before this one waits for storage that others can still free. */
    private function heldBack(OfflineDownload $download, StorageRoom $room, ?int $stored): bool
    {
        $ahead = $this->downloads->reservationsWaitingAhead($download);
        if ($ahead === []) {
            return false;
        }
        $stored ??= $this->files->storedBytes();

        return array_any($ahead, static fn (int $reservation): bool => $room->couldHold($reservation, $stored));
    }

    private function room(): StorageRoom
    {
        return new StorageRoom($this->limit(), $this->downloads->storageInUse(), $this->downloads->storageReserved(), $this->space->freeBytes());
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
