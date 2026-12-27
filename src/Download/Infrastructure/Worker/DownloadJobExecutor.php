<?php

declare(strict_types=1);

namespace App\Download\Infrastructure\Worker;

use App\Download\Application\Port\DownloadFilesInterface;
use App\Download\Application\Port\DownloadSlotInterface;
use App\Download\Application\Service\DownloadEligibility;
use App\Download\Application\Service\DownloadFileMetadata;
use App\Download\Application\Service\StorageAdmission;
use App\Download\Domain\Model\DownloadLease;
use App\Download\Domain\Model\FailureReason;
use App\Download\Domain\Model\OfflineDownload;
use App\Download\Domain\Model\PreparationStage;
use App\Download\Domain\Model\QueueReason;
use App\Download\Domain\Model\RateMode;
use App\Download\Domain\Repository\OfflineDownloadRepositoryInterface;
use App\Shared\Domain\Model\Uuid;
use App\Shared\Infrastructure\Swoole\Async;
use App\Shared\Infrastructure\Worker\NativeExecutionException;
use App\Transcode\Application\DTO\DownloadRateMode;
use App\Transcode\Application\DTO\OfflineEncodeError;
use App\Transcode\Application\DTO\OfflineEncodeRequest;
use App\Transcode\Application\Exception\OfflineEncodeFailedException;
use App\Transcode\Application\Port\OfflineEncodeInterface;
use Closure;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Throwable;

/**
 * Prepares one download in a media child: it claims the row under a new lease generation, checks the
 * member's eligibility, measures a quality-level download that has no estimate by its samples and
 * reserves its storage from the result, encodes the file, hashes it in pieces and makes the row ready.
 * A run whose slot is taken back or whose worker stops ends its running command, keeps its closed
 * chunks and audio tracks, and leaves the row paused or queued under its lease. A run that ends the
 * download or makes it ready admits the downloads waiting for the storage it freed. Its work and its
 * file live under the download's directory in the convert storage.
 *
 * Whatever goes wrong after the claim ends the download, not the child: a child that exits with an
 * error costs its worker the slot, and the row it left behind would be claimed again without end.
 */
final readonly class DownloadJobExecutor
{
    /** The file's name in the download's directory. */
    public const string FILE = 'file.mp4';

    private const float HOLD_POLL_SECONDS = 0.05;

    public function __construct(
        private OfflineDownloadRepositoryInterface $downloads,
        private DownloadEligibility $eligibility,
        private OfflineEncodeInterface $encode,
        private DownloadEncodeThreads $threads,
        private DownloadSampling $sampling,
        private StorageAdmission $admission,
        private DownloadFilesInterface $files,
        private DownloadFileMetadata $metadata,
        private LoggerInterface $logger,
        #[Autowire(env: 'CONVERT_STORAGE_PATH')]
        private string $storagePath,
    ) {
    }

    /**
     * @param Closure(): bool $stopRequested
     *
     * @throws NativeExecutionException when a command of the ended download may still run on the slot
     */
    public function run(Uuid $downloadId, string $holder, DownloadSlotInterface $slot, Closure $stopRequested): void
    {
        if ($this->downloads->failAbandoned($downloadId, DownloadRun::LAPSED_LEASES)) {
            $this->logger->error('A download failed because its media child died in several runs in a row.', ['download' => $this->downloads->findById($downloadId)?->getPublicId()->toString()]);
            $this->releaseStorage(true);

            return;
        }
        $lease = $this->downloads->claim($downloadId, $holder, DownloadRun::LEASE_SECONDS);
        $download = $lease === null ? null : $this->downloads->findById($downloadId);
        if ($lease === null || $download === null) {
            return;
        }
        try {
            $this->prepare($download, $lease, $slot, $stopRequested);
        } catch (OfflineEncodeFailedException $failure) {
            $this->logger->warning('A download failed to encode.', ['download' => $download->getPublicId()->toString(), 'reason' => $failure->error->value, 'exception' => $failure]);
            if ($failure->error === OfflineEncodeError::ServerStorageFull) {
                // Admitting the waiting downloads here would claim this one again while the disk is
                // still full.
                $this->downloads->release($lease, QueueReason::Storage);

                return;
            }
            $this->releaseStorage($this->downloads->release($lease, FailureReason::from($failure->error->value)));
        } catch (Throwable $failure) {
            $this->logger->error('A download ended on an unexpected error.', ['download' => $download->getPublicId()->toString(), 'exception' => $failure]);
            $this->releaseStorage($this->downloads->release($lease, FailureReason::EncodeFailed));
            if ($failure instanceof NativeExecutionException && $failure->uncertain) {
                throw $failure;
            }
        }
    }

    /** @param Closure(): bool $stopRequested */
    private function prepare(OfflineDownload $download, DownloadLease $lease, DownloadSlotInterface $slot, Closure $stopRequested): void
    {
        $video = $download->getVideoId();
        $refusal = $video === null ? null : $this->eligibility->refusalForVideoId($download->getUserId(), $video);
        if ($video === null || $refusal !== null) {
            $this->releaseStorage($this->downloads->release($lease, $refusal?->cancellation() ?? FailureReason::SourceUnavailable));

            return;
        }
        $directory = $this->directory($download);
        $run = new DownloadRun($this->downloads, $lease, $download->getStage(), $download->getState()->encoderPin, $directory . '/work', $slot, $stopRequested);
        $bytes = $this->estimated($download, $video, $directory, $run)
            ? $this->encode->encode($this->request($download, $video, $directory), $run)
            : null;
        $sha256 = $bytes === null ? null : $this->checksum($directory . '/' . self::FILE, $run);
        if ($bytes === null || $sha256 === null) {
            $deferral = $run->deferral();
            if ($deferral !== null) {
                $this->downloads->release($lease, $deferral);
            }

            return;
        }
        if ($this->downloads->complete($lease, $bytes, $sha256)) {
            new Filesystem()->remove($directory . '/work');
            $this->releaseStorage(true);
        }
    }

    /**
     * A download that ended or became ready frees the reservation, or its part above the file, for
     * the downloads waiting for storage. Their admission runs in its own transaction; one that fails
     * leaves them waiting for the next request, cancellation or purge, and the download as it ended.
     */
    private function releaseStorage(bool $released): void
    {
        if (!$released) {
            return;
        }
        try {
            $this->admission->readmit();
        } catch (Throwable $failure) {
            $this->logger->error('The downloads waiting for storage could not be admitted again.', ['exception' => $failure]);
        }
    }

    public function directory(OfflineDownload $download): string
    {
        return $this->storagePath . '/downloads/' . $download->getPublicId()->toString();
    }

    /**
     * A quality-level download without an estimate takes one from its samples, writes it to the row and
     * reserves storage from it before its first encode.
     *
     * @return bool false when the run stopped or lost its lease
     */
    private function estimated(OfflineDownload $download, Uuid $video, string $directory, DownloadRun $run): bool
    {
        if ($download->getSelection()->rateMode !== RateMode::Quality || $download->getEstimate() !== null) {
            return true;
        }
        $estimate = $this->sampling->forDownload($download, $video, $directory . '/work/samples', $run, $this->threads->perCommand());

        return $estimate !== null
            && $this->admission->admitMeasured($run->lease, $download, $estimate);
    }

    private function request(OfflineDownload $download, Uuid $video, string $directory): OfflineEncodeRequest
    {
        $selection = $download->getSelection();
        $source = $download->getState()->sourcePin;
        if ($selection->original || $selection->rateMode === null) {
            throw new RuntimeException('A download of the source file needs no encode.');
        }

        return new OfflineEncodeRequest(
            $video,
            $source->contentHash,
            $source->sizeBytes,
            $source->modifiedAt,
            (string) $selection->resolution,
            (string) $selection->videoCodec,
            DownloadRateMode::from($selection->rateMode->value),
            (int) $selection->rateValue,
            $selection->audioStreams,
            $selection->copiedAudioStreams,
            $selection->subtitles,
            $selection->burnInSubtitle,
            $selection->keepHdr,
            $download->getState()->encoderPin?->encoder,
            $directory . '/work',
            $directory . '/' . self::FILE,
            $this->threads->perCommand(),
            $this->metadata->of($download->getUserId(), $video),
        );
    }

    /**
     * The file's SHA-256, read in pieces so the run answers its slot between them and waits out a
     * hold before the next one; null when the run stopped, which hashes the file again on resume.
     */
    private function checksum(string $path, DownloadRun $run): ?string
    {
        return $this->files->checksum((string) realpath($path), static function (int $read, int $size) use ($run): bool {
            $run->record(PreparationStage::Checksum, $size === 0 ? 100 : intdiv(100 * $read, $size));
            while ($run->proceed()) {
                if (!$run->held()) {
                    return true;
                }
                Async::sleep(self::HOLD_POLL_SECONDS);
            }

            return false;
        });
    }
}
