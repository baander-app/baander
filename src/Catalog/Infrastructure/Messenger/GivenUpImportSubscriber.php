<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Messenger;

use App\Library\Application\Message\FilesDiscovered;
use App\Library\Application\Port\LibraryMediaFilesInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;

/**
 * Lets the next scan publish the files of an import that failed for good. The scan recorded their new
 * content before the import ran, so later scans would take them for unchanged: a title would keep the
 * old tags, and a new file would never become one.
 */
final readonly class GivenUpImportSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private LibraryMediaFilesInterface $mediaFiles,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [WorkerMessageFailedEvent::class => 'onMessageFailed'];
    }

    public function onMessageFailed(WorkerMessageFailedEvent $event): void
    {
        $message = $event->getEnvelope()->getMessage();
        if (!$event->willRetry() && $message instanceof FilesDiscovered) {
            $this->mediaFiles->recordFailedImports($message->libraryId, array_column($message->files, 'hash', 'absolutePath'));
        }
    }
}
