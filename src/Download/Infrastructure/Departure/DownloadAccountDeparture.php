<?php

declare(strict_types=1);

namespace App\Download\Infrastructure\Departure;

use App\Download\Domain\Model\CancellationReason;
use App\Download\Domain\Repository\DownloadEstimateRepositoryInterface;
use App\Download\Domain\Repository\OfflineDownloadRepositoryInterface;
use App\Shared\Application\Port\AccountDepartureParticipantInterface;
use App\Shared\Application\Port\AccountDepartureReason;
use App\Shared\Domain\Model\Uuid;

/**
 * Locks a departing member's downloads, then their estimates, FOR UPDATE in ID order, inside
 * Auth's transaction and after its FOR NO KEY UPDATE on the user's row. A disable then cancels the
 * downloads and estimates still in work and releases the prepared files; a deletion writes nothing
 * and leaves the rows to the cascade.
 *
 * The locks come before the user row's DELETE because a cascade deletes the user's row before the
 * rows that refer to it. A writer that holds a download row and then takes FOR KEY SHARE on the
 * user's row, through an insert that refers to the user or a second write to the same row in its
 * transaction, which checks the row's foreign keys again, would wait on the deleted user row while
 * the cascade waited on it. Locked here first, the deletion waits for that writer while it holds
 * the user's row only in a mode that FOR KEY SHARE passes. A writer that holds an estimate and then
 * a download inverts this order; writers lock a download before an estimate. Presets have no work
 * writer, so the cascade deletes them without a lock of their own.
 */
final readonly class DownloadAccountDeparture implements AccountDepartureParticipantInterface
{
    public function __construct(
        private OfflineDownloadRepositoryInterface $downloads,
        private DownloadEstimateRepositoryInterface $estimates,
    ) {
    }

    public function depart(Uuid $userId, AccountDepartureReason $reason): void
    {
        if ($reason === AccountDepartureReason::DeletionBegan) {
            // The rows go with the account within moments, and nobody can fetch one of its files any more.
            return;
        }
        $downloads = $this->downloads->lockOwnedBy($userId);
        $estimates = $this->estimates->lockOwnedBy($userId);
        if ($reason === AccountDepartureReason::AccountDeleted) {
            return;
        }

        foreach ($downloads as $download) {
            if ($download->withdraw(CancellationReason::AccountDeparted)) {
                $this->downloads->save($download);
            }
        }
        foreach ($estimates as $estimate) {
            if ($estimate->cancel(CancellationReason::AccountDeparted)) {
                $this->estimates->save($estimate);
            }
        }
    }
}
