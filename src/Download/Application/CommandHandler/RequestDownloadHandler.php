<?php

declare(strict_types=1);

namespace App\Download\Application\CommandHandler;

use App\Download\Application\Command\RequestDownloadCommand;
use App\Download\Application\DTO\DownloadChoiceReason;
use App\Download\Application\DTO\DownloadRefusal;
use App\Download\Application\DTO\DownloadSource;
use App\Download\Application\DTO\RequestedDownload;
use App\Download\Application\Service\DownloadIntake;
use App\Download\Application\Service\DownloadOffer;
use App\Download\Application\Service\StorageAdmission;
use App\Download\Domain\Repository\OfflineDownloadRepositoryInterface;
use App\Session\Application\Port\DeviceOwnershipInterface;
use App\Shared\Application\Exception\ConflictException;
use App\Shared\Application\Exception\InvalidInputException;
use App\Shared\Application\Port\TransactionPortInterface;
use InvalidArgumentException;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Creates a member's download once per request ID: a repeat answers the download the first request
 * created, whatever has become of it or of the member since. A new one is checked against the
 * member's eligibility, the choices the video offers the device and the member's devices, pinned to
 * its source, and queued within the member's limit of downloads at once and the storage limit.
 */
final readonly class RequestDownloadHandler
{
    /** The `reason` of the invalid input a device that is not the member's is answered with. */
    public const string UNKNOWN_DEVICE = 'unknown_device';

    public function __construct(
        private OfflineDownloadRepositoryInterface $downloads,
        private DeviceOwnershipInterface $devices,
        private DownloadOffer $offer,
        private DownloadIntake $intake,
        private StorageAdmission $admission,
        private TransactionPortInterface $transaction,
    ) {
    }

    /**
     * @return RequestedDownload|DownloadRefusal|DownloadChoiceReason a refusal of the member, or the reason the choices do not offer the selection
     *
     * @throws InvalidInputException    when the device is not one of the member's
     * @throws ConflictException        when the member is at their limit of downloads at once
     * @throws InvalidArgumentException when the selection names a resolution, codec or audio track the video does not offer
     */
    #[AsMessageHandler]
    public function __invoke(RequestDownloadCommand $command): RequestedDownload|DownloadRefusal|DownloadChoiceReason
    {
        $existing = $this->downloads->findByRequestId($command->member, $command->requestId);
        if ($existing !== null) {
            return new RequestedDownload($existing, false);
        }
        $source = $this->offer->offer($command->member, $command->video, $command->capabilities, $command->selection);
        if (!$source instanceof DownloadSource) {
            return $source;
        }
        if (!$this->devices->ownsDevice($command->member, $command->device)) {
            throw new InvalidInputException('The device is not one of the member\'s registered devices.', ['reason' => self::UNKNOWN_DEVICE]);
        }
        if (!$command->selection->original) {
            $this->admission->readmit();
        }

        return $this->transaction->run(function () use ($command, $source): RequestedDownload {
            $this->downloads->lockRequests($command->member);
            $existing = $this->downloads->findByRequestId($command->member, $command->requestId);

            return $existing === null
                ? new RequestedDownload($this->intake->enqueue($command->member, $command->device, $source, $command->selection, $command->requestId), true)
                : new RequestedDownload($existing, false);
        });
    }
}
