<?php

declare(strict_types=1);

namespace App\Media\Infrastructure;

use App\Media\Application\Command\DeleteImageFilesCommand;
use App\Media\Application\Port\LibraryImagesInterface;
use App\Media\Domain\Repository\ImageRepositoryInterface;
use App\Shared\Domain\Model\Uuid;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Throwable;

final readonly class LibraryImages implements LibraryImagesInterface
{
    public function __construct(
        private ImageRepositoryInterface $images,
        private MessageBusInterface $messageBus,
        private LoggerInterface $logger,
    ) {
    }

    public function deleteSome(Uuid $libraryId, int $most): array
    {
        return $this->images->deleteSomeOfLibrary($libraryId, $most);
    }

    public function deleteFiles(array $paths): void
    {
        foreach (array_chunk($paths, DeleteImageFilesCommand::MAX_PATHS) as $chunk) {
            try {
                $this->messageBus->dispatch(new DeleteImageFilesCommand($chunk));
            } catch (Throwable $exception) {
                $this->logger->error('Failed to queue the deletion of image files', [
                    'paths' => $chunk,
                    'error' => $exception->getMessage(),
                ]);
            }
        }
    }
}
