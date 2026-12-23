<?php

declare(strict_types=1);

namespace App\Download\Application\MessageHandler;

use App\Catalog\Application\Port\VideoPortInterface;
use App\Download\Application\DTO\DownloadSource;
use App\Download\Application\Message\ComputeOriginalChecksum;
use App\Download\Application\Port\DownloadFilesInterface;
use App\Download\Application\Port\DownloadSourcePinsInterface;
use App\Download\Application\Service\DownloadEligibility;
use App\Download\Application\Service\DownloadOffer;
use App\Download\Application\Service\OriginalChecksums;
use App\Download\Domain\Model\CancellationReason;
use App\Download\Domain\Model\DownloadLease;
use App\Download\Domain\Model\FailureReason;
use App\Download\Domain\Model\OfflineDownload;
use App\Download\Domain\Model\PreparationStage;
use App\Download\Domain\Repository\OfflineDownloadRepositoryInterface;
use App\Shared\Domain\Model\Uuid;
use Closure;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Prepares an Original by its checksum under a lease, as a work child prepares a conversion: it
 * claims the download under the next generation, checks the member's eligibility and the pin, hashes
 * the library file in pieces while it renews the lease, checks the pin again and makes the download
 * ready with the file's size and SHA-256. A source that changed fails the download with
 * `source_changed`, one that is gone with `source_unavailable`. A download that moved on is left
 * alone, so a redelivered message does nothing.
 *
 * One checksum runs at a time, because the transport also carries mails and library scans and one
 * consumer serves it by default: a message that finds another checksum's live lease leaves its
 * download waiting, and the end of a checksum queues the next one.
 */
final readonly class ComputeOriginalChecksumHandler
{
    private const int LEASE_SECONDS = 30;
    private const float RENEW_SECONDS = 10.0;

    public function __construct(
        private OfflineDownloadRepositoryInterface $downloads,
        private DownloadEligibility $eligibility,
        private VideoPortInterface $videos,
        private DownloadOffer $offer,
        private DownloadSourcePinsInterface $pins,
        private DownloadFilesInterface $files,
        private OriginalChecksums $checksums,
        private LoggerInterface $logger,
    ) {
    }

    #[AsMessageHandler(fromTransport: 'async', sign: true)]
    public function __invoke(ComputeOriginalChecksum $message): void
    {
        $this->prepare($message->download);
        $this->checksums->startNext();
    }

    private function prepare(Uuid $original): void
    {
        $download = $this->downloads->findById($original);
        $lease = $download?->awaitsChecksum() === true
            ? $this->downloads->claimChecksum($download, sprintf('checksum:%s:%d', gethostname() ?: 'host', getmypid()), self::LEASE_SECONDS)
            : null;
        if ($download === null || $lease === null) {
            return;
        }
        $source = $this->source($download);
        if (!$source instanceof DownloadSource) {
            $this->downloads->release($lease, $source);

            return;
        }
        $path = $source->metadata->filePath;
        try {
            $sha256 = $this->files->checksum($path, $this->monitor($lease));
        } catch (RuntimeException $unreadable) {
            $this->logger->warning('An Original\'s source could not be read for its checksum.', ['download' => $download->getPublicId()->toString(), 'exception' => $unreadable]);
            $this->downloads->release($lease, FailureReason::SourceUnavailable);

            return;
        }
        if ($sha256 === null) {
            return;
        }
        $pinned = $download->getState()->sourcePin;
        if ($this->pins->pin($pinned->contentHash, $path)?->matches($pinned) !== true) {
            $this->downloads->release($lease, FailureReason::SourceChanged);
        } elseif ($pinned->sizeBytes < 1) {
            $this->downloads->release($lease, FailureReason::SourceUnavailable);
        } else {
            $this->downloads->complete($lease, $pinned->sizeBytes, $sha256);
        }
    }

    /** The source to hash, or what ends the download: the member's refusal or the source's loss. */
    private function source(OfflineDownload $download): DownloadSource|FailureReason|CancellationReason
    {
        $member = $download->getUserId();
        $video = $download->getVideoId();
        $publicId = $video === null ? null : $this->videos->findByUuid($video)?->getPublicId();
        if ($publicId === null) {
            return FailureReason::SourceUnavailable;
        }
        $refusal = $this->eligibility->refusal($member, $publicId);
        if ($refusal !== null) {
            return $refusal->cancellation();
        }
        $source = $this->offer->source($member, $publicId);

        return match (true) {
            $source === null => FailureReason::SourceUnavailable,
            !$source->pin->matches($download->getState()->sourcePin) => FailureReason::SourceChanged,
            default => $source,
        };
    }

    /**
     * Answers the hash before each piece: it renews the lease and records the progress every
     * RENEW_SECONDS, and answers false once the lease is lost.
     *
     * @return Closure(int, int): bool
     */
    private function monitor(DownloadLease $lease): Closure
    {
        $next = self::now() + self::RENEW_SECONDS;

        return function (int $read, int $size) use ($lease, &$next): bool {
            if (self::now() < $next) {
                return true;
            }
            $next = self::now() + self::RENEW_SECONDS;

            return $this->downloads->renew($lease, self::LEASE_SECONDS)
                && $this->downloads->recordProgress($lease, PreparationStage::Checksum, $size === 0 ? 100 : intdiv(100 * $read, $size));
        };
    }

    private static function now(): float
    {
        return hrtime(true) / 1e9;
    }
}
