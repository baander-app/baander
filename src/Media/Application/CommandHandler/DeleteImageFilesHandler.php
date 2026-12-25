<?php

declare(strict_types=1);

namespace App\Media\Application\CommandHandler;

use App\Media\Application\Command\DeleteImageFilesCommand;
use App\Media\Application\Port\StoragePortInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Throwable;

/** A file that cannot be deleted is logged and the others go on. */
final readonly class DeleteImageFilesHandler
{
    public function __construct(
        private StoragePortInterface $storage,
        private LoggerInterface $logger,
    ) {
    }

    #[AsMessageHandler(fromTransport: 'async', sign: true)]
    public function __invoke(DeleteImageFilesCommand $command): void
    {
        foreach ($command->paths as $path) {
            try {
                $this->storage->delete($path);
                $this->storage->deleteDerived($path, pathinfo($path, PATHINFO_EXTENSION));
            } catch (Throwable $exception) {
                $this->logger->error('Failed to delete the file of an image whose library was deleted', [
                    'path' => $path,
                    'error' => $exception->getMessage(),
                ]);
            }
        }
    }
}
