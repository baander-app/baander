<?php

declare(strict_types=1);

namespace App\Download\Application\Service;

use App\Download\Application\Message\ComputeOriginalChecksum;
use App\Download\Domain\Model\OfflineDownload;
use App\Download\Domain\Repository\OfflineDownloadRepositoryInterface;
use App\Shared\Domain\Model\Uuid;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * Queues an Original's checksum off the request path. Inside a command handler the message leaves
 * once that handler returned, after its transaction committed, so the checksum never looks for a
 * download that is not there yet and never runs for one that rolled back. One checksum runs at a
 * time; its end queues the next, and the purge does after a consumer died in one.
 */
final readonly class OriginalChecksums
{
    public function __construct(
        private MessageBusInterface $bus,
        private OfflineDownloadRepositoryInterface $downloads,
    ) {
    }

    public function start(OfflineDownload $download): void
    {
        if ($download->awaitsChecksum()) {
            $this->queue($download->getId());
        }
    }

    /** @return bool whether an Original waited while no checksum ran */
    public function startNext(): bool
    {
        $next = $this->downloads->nextChecksum();
        if ($next !== null) {
            $this->queue($next);
        }

        return $next !== null;
    }

    private function queue(Uuid $download): void
    {
        $this->bus->dispatch(new ComputeOriginalChecksum($download), [new DispatchAfterCurrentBusStamp()]);
    }
}
