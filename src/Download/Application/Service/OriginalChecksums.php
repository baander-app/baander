<?php

declare(strict_types=1);

namespace App\Download\Application\Service;

use App\Download\Application\Message\ComputeOriginalChecksum;
use App\Download\Domain\Model\OfflineDownload;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * Queues an Original's checksum off the request path. Inside a command handler the message leaves
 * once that handler returned, after its transaction committed, so the checksum never looks for a
 * download that is not there yet and never runs for one that rolled back. The purge queues again
 * the Originals whose checksum no holder took.
 */
final readonly class OriginalChecksums
{
    public function __construct(
        private MessageBusInterface $bus,
    ) {
    }

    public function start(OfflineDownload $download): void
    {
        if ($download->awaitsChecksum()) {
            $this->bus->dispatch(new ComputeOriginalChecksum($download->getId()), [new DispatchAfterCurrentBusStamp()]);
        }
    }
}
