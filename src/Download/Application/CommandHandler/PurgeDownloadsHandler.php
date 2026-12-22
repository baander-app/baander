<?php

declare(strict_types=1);

namespace App\Download\Application\CommandHandler;

use App\Download\Application\Command\PurgeDownloadsCommand;
use App\Download\Application\Port\DownloadFilesInterface;
use App\Download\Application\Service\DownloadEligibility;
use App\Download\Application\Service\OriginalChecksums;
use App\Download\Application\Service\StorageAdmission;
use App\Download\Application\Settings\DownloadSettingDefinitions;
use App\Download\Domain\Model\DownloadEstimate;
use App\Download\Domain\Repository\DownloadEstimateRepositoryInterface;
use App\Download\Domain\Repository\OfflineDownloadRepositoryInterface;
use App\Shared\Application\JobCancelledException;
use App\Shared\Application\Port\JobCancellationCheckpointInterface;
use App\Shared\Application\Port\SystemSettingsPortInterface;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\PublicId;
use Closure;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Ends downloads first, then reads the disk. The state changes run a batch per statement, each
 * skipping the rows another transaction holds, so a cancellation or an account departure is not
 * waited for and the next run takes what it skipped. The disk pass lists the directories before it
 * reads their downloads, since a download's row exists before its directory: a directory goes when
 * its download ended and no work child holds a lease on it, under the row's lock so a retry cannot
 * queue the download again in between, or when it has no download and nothing changed it for an
 * hour. Estimate directories go the same way once their estimates ended. The storage the run freed
 * admits the downloads waiting for it, after the run's transactions committed.
 */
final readonly class PurgeDownloadsHandler
{
    public const int BATCH = 100;

    /** How long a directory without a download stays unchanged before it goes: a work child whose download was deleted stops within a lease. */
    public const int ORPHAN_SECONDS = 3600;

    /** How long an ended estimate stays unchanged before its samples go: a result that replaced a running estimate ends it without its holder. */
    public const int SETTLED_ESTIMATE_SECONDS = 60;

    /** How long an Original's checksum waits unclaimed before the purge queues it again. */
    public const int CHECKSUM_RETRY_SECONDS = 900;

    public function __construct(
        private OfflineDownloadRepositoryInterface $downloads,
        private DownloadEstimateRepositoryInterface $estimates,
        private DownloadFilesInterface $files,
        private SystemSettingsPortInterface $settings,
        private StorageAdmission $admission,
        private OriginalChecksums $checksums,
        private DownloadEligibility $eligibility,
        private TransactionPortInterface $transaction,
        private JobCancellationCheckpointInterface $checkpoint,
    ) {
    }

    /**
     * @return string the run's outcome, which the scheduler records and the console prints
     *
     * @throws JobCancelledException when an operator cancelled the run
     */
    #[AsMessageHandler]
    public function __invoke(PurgeDownloadsCommand $command): string
    {
        $expired = $this->batched(fn (): int => $this->downloads->expireFetched(self::BATCH));
        $unfetchedDays = (int) $this->settings->get(DownloadSettingDefinitions::UNFETCHED_DAYS);
        $released = $this->batched(fn (): int => $this->downloads->releaseUnfetched($unfetchedDays, self::BATCH));
        $released += $this->releaseIneligible();
        $removed = $this->removeDownloadDirectories();
        $estimates = $this->removeEstimateDirectories();
        $indexes = $this->files->removeSourceIndexesOlderThan(DownloadEstimate::FRESH_DAYS * 86_400);
        $restarted = 0;
        foreach ($this->downloads->awaitingChecksum(self::CHECKSUM_RETRY_SECONDS, self::BATCH) as $original) {
            $found = $this->downloads->findById($original);
            if ($found !== null) {
                $this->checksums->start($found);
                ++$restarted;
            }
        }
        $this->admission->readmit();

        return sprintf(
            'Expired %d and released %d unfetched, video-less or no-longer-eligible downloads; removed %d download and %d estimate directories and %d source indexes; queued %d Original checksums again.',
            $expired,
            $released,
            $removed,
            $estimates,
            $indexes,
            $restarted,
        );
    }

    /**
     * Re-evaluates the access of downloads that hold a prepared file, in ID-keyed batches, and
     * releases the files whose owner can no longer fetch them. Each batch is its own transaction
     * that locks the rows it reads, so an account departure or revocation is not waited for.
     */
    private function releaseIneligible(): int
    {
        $released = 0;
        $afterId = null;
        do {
            $this->checkpoint->check();
            $fetched = 0;
            $released += $this->transaction->run(function () use (&$afterId, &$fetched): int {
                $changed = 0;
                $downloads = $this->downloads->lockHeldFilesAfter($afterId, self::BATCH);
                $fetched = count($downloads);
                foreach ($downloads as $download) {
                    $afterId = $download->getId();
                    $refusal = $this->eligibility->refusalForDownload($download);
                    if ($refusal !== null && $download->withdraw($refusal->cancellation())
                            && $this->downloads->save($download)) {
                        ++$changed;
                    }
                }

                return $changed;
            });
        } while ($fetched === self::BATCH);

        return $released;
    }

    /** @param Closure(): int $batch */
    private function batched(Closure $batch): int
    {
        $total = 0;
        do {
            $this->checkpoint->check();
            $changed = $batch();
            $total += $changed;
        } while ($changed === self::BATCH);

        return $total;
    }

    private function removeDownloadDirectories(): int
    {
        $removed = 0;
        foreach (array_chunk($this->files->downloadDirectories(), self::BATCH, true) as $directories) {
            $this->checkpoint->check();
            $ids = self::ids($directories);
            $removed += $this->transaction->run(function () use ($ids): int {
                $ended = $this->downloads->lockEndedWithFiles($ids);
                foreach ($ended as $download) {
                    $this->files->removeDownload($download);
                }

                return count($ended);
            });
            foreach (self::orphans($directories, $this->downloads->existing($ids)) as $orphan) {
                $this->files->removeDownload($orphan);
                ++$removed;
            }
        }

        return $removed;
    }

    private function removeEstimateDirectories(): int
    {
        $removed = 0;
        foreach (array_chunk($this->files->estimateDirectories(), self::BATCH, true) as $directories) {
            $this->checkpoint->check();
            $ids = self::ids($directories);
            foreach ([...$this->estimates->settled($ids, self::SETTLED_ESTIMATE_SECONDS), ...self::orphans($directories, $this->estimates->existing($ids))] as $estimate) {
                $this->files->removeEstimate($estimate);
                ++$removed;
            }
        }

        return $removed;
    }

    /**
     * @param array<string, int> $directories
     * @return list<PublicId>
     */
    private static function ids(array $directories): array
    {
        $names = array_map(strval(...), array_keys($directories));

        return array_map(PublicId::fromString(...), $names);
    }

    /**
     * The directories without a row that nothing changed for ORPHAN_SECONDS.
     *
     * @param array<string, int> $directories the last change by public ID
     * @param list<PublicId> $existing
     * @return list<PublicId>
     */
    private static function orphans(array $directories, array $existing): array
    {
        $known = array_flip(array_map(static fn (PublicId $id): string => $id->toString(), $existing));
        $before = time() - self::ORPHAN_SECONDS;
        $orphans = [];
        foreach ($directories as $name => $changed) {
            if (!isset($known[(string) $name]) && $changed < $before) {
                $orphans[] = PublicId::fromString((string) $name);
            }
        }

        return $orphans;
    }
}
