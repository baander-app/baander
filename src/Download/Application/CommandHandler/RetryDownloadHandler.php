<?php

declare(strict_types=1);

namespace App\Download\Application\CommandHandler;

use App\Catalog\Application\Port\VideoPortInterface;
use App\Download\Application\Command\RetryDownloadCommand;
use App\Download\Application\DTO\DownloadChoiceReason;
use App\Download\Application\DTO\DownloadDevice;
use App\Download\Application\DTO\DownloadRefusal;
use App\Download\Application\DTO\OfferedDownload;
use App\Download\Application\DTO\RequestedDownload;
use App\Download\Application\Service\DownloadEligibility;
use App\Download\Application\Service\DownloadIntake;
use App\Download\Application\Service\DownloadOffer;
use App\Download\Application\Service\OriginalChecksums;
use App\Download\Application\Service\StorageAdmission;
use App\Download\Domain\Model\DownloadState;
use App\Download\Domain\Model\OfflineDownload;
use App\Download\Domain\Repository\OfflineDownloadRepositoryInterface;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Model\PublicId;
use InvalidArgumentException;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Queues a member's failed download again. While its source is the file it was pinned to, the same
 * download waits at the back of the queue and its work child resumes from what it kept, unless the
 * purge removed it, or starts again on another encoder; an Original is prepared by its checksum
 * again. A source that changed since gets a new download of the same selection, offered afresh to the
 * device as the failed download's request declared it and pinned to the file as it is now, under a
 * request ID derived from the failed one, so a repeated retry answers that download.
 *
 * The member's request lock comes first, then the admission lock, then the download's row.
 */
final readonly class RetryDownloadHandler
{
    /** The `reason` of the conflict a download that did not fail is answered with. */
    public const string NOT_RETRYABLE = 'not_retryable';

    /** The `reason` of the conflict a download whose video or file is gone is answered with. */
    public const string SOURCE_UNAVAILABLE = 'source_unavailable';

    /** The `reason` of the conflict a download is answered with whose changed source lacks what it chose. */
    public const string SOURCE_CHANGED = 'source_changed';

    public function __construct(
        private OfflineDownloadRepositoryInterface $downloads,
        private DownloadEligibility $eligibility,
        private VideoPortInterface $videos,
        private DownloadOffer $offer,
        private DownloadIntake $intake,
        private StorageAdmission $admission,
        private OriginalChecksums $checksums,
        private TransactionPortInterface $transaction,
    ) {
    }

    /**
     * @return RequestedDownload|DownloadRefusal|DownloadChoiceReason|null the download queued again or the new one; a refusal of the member; the reason a changed source does not offer the selection; null when the member has no download with the public ID
     *
     * @throws ConflictException when the download did not fail, its source is gone or lacks a chosen track, or the member is at their limit of downloads at once
     */
    #[AsMessageHandler]
    public function __invoke(RetryDownloadCommand $command): RequestedDownload|DownloadRefusal|DownloadChoiceReason|null
    {
        $stored = $this->admission->readmit();

        return $this->transaction->run(function () use ($command, $stored): RequestedDownload|DownloadRefusal|DownloadChoiceReason|null {
            $this->downloads->lockRequests($command->member);
            $failed = $this->downloads->findByPublicId($command->download);
            if ($failed === null || !$failed->getUserId()->equals($command->member)) {
                return null;
            }
            self::assertFailed($failed);
            $video = $failed->getVideoId();
            $refusal = $video === null ? null : $this->eligibility->refusalForVideoId($command->member, $video);
            if ($refusal !== null) {
                return $refusal;
            }
            $publicId = $video === null ? null : $this->videos->findByUuid($video)?->getPublicId();
            $source = $publicId === null ? null : $this->offer->source($command->member, $publicId);
            if ($publicId === null || $source === null) {
                throw new ConflictException('The download\'s video or its file is gone.', ['reason' => self::SOURCE_UNAVAILABLE]);
            }

            return $source->pin->matches($failed->getState()->sourcePin)
                ? $this->requeue($command, $stored)
                : $this->replace($failed, $publicId, $stored);
        });
    }

    private function requeue(RetryDownloadCommand $command, ?int $stored): RequestedDownload
    {
        $this->downloads->lockAdmission();
        $download = $this->downloads->lockOwned($command->member, $command->download);
        if ($download === null) {
            throw new ConflictException('The download is gone.', ['reason' => self::NOT_RETRYABLE]);
        }
        self::assertFailed($download);
        $this->intake->assertBelowActiveLimit($command->member);
        $download->requeue();
        if (!$download->getSelection()->original) {
            $this->admission->admit($download, $stored);
        }
        $this->downloads->save($download);
        $this->checksums->start($download);

        return new RequestedDownload($download, false);
    }

    private function replace(OfflineDownload $failed, PublicId $video, ?int $stored): RequestedDownload|DownloadRefusal|DownloadChoiceReason
    {
        $member = $failed->getUserId();
        $requestId = 'retry:' . $failed->getPublicId()->toString();
        $existing = $this->downloads->findByRequestId($member, $requestId);
        if ($existing !== null) {
            return new RequestedDownload($existing, false);
        }
        try {
            $device = DownloadDevice::fromArray($failed->getState()->deviceCapabilities);
            $offered = $this->offer->offer($member, $video, $device, $failed->getSelection());
        } catch (InvalidArgumentException $lacking) {
            throw new ConflictException($lacking->getMessage(), ['reason' => self::SOURCE_CHANGED]);
        }

        return $offered instanceof OfferedDownload
            ? new RequestedDownload($this->intake->enqueue($member, $failed->getDevicePublicId(), $device, $offered, $requestId, $stored), true)
            : $offered;
    }

    private static function assertFailed(OfflineDownload $download): void
    {
        if ($download->getDownloadState() !== DownloadState::Failed) {
            throw new ConflictException(sprintf('Only a failed download is retried; this one is %s.', $download->getDownloadState()->value), ['reason' => self::NOT_RETRYABLE]);
        }
    }
}
