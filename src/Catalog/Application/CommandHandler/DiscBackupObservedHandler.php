<?php

declare(strict_types=1);

namespace App\Catalog\Application\CommandHandler;

use App\Catalog\Application\Port\VideoMatchRequestInterface;
use App\Catalog\Application\Service\MovieDiscIngest;
use App\Library\Application\Message\DiscBackupObserved;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Throwable;

/**
 * Binds the titles of a disc backup a scan confirmed and asks for the movie's match when the
 * feature gets a new placement. An absent or unconfirmed backup changes no binding: availability
 * reads the observation itself, so its titles keep their Videos and resume positions until it
 * returns.
 */
final readonly class DiscBackupObservedHandler
{
    public function __construct(
        private MovieDiscIngest $ingest,
        private VideoMatchRequestInterface $videoMatches,
        private LoggerInterface $logger,
    ) {
    }

    #[AsMessageHandler(sign: true)]
    public function __invoke(DiscBackupObserved $message): void
    {
        if (!$message->isConfirmed() || !$this->ingest->ingest($message->backupId)) {
            return;
        }
        try {
            $this->videoMatches->requestAfterImport($message->libraryId, [$message->relativePath]);
        } catch (Throwable $failure) {
            $this->logger->warning('A disc backup was imported but its match request could not be queued.', [
                'library_id' => $message->libraryId->toString(),
                'exception' => $failure,
            ]);
        }
    }
}
