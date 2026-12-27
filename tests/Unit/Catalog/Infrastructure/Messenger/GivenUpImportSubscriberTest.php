<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Infrastructure\Messenger;

use App\Catalog\Infrastructure\Messenger\GivenUpImportSubscriber;
use App\Library\Application\Message\DiscoveredFile;
use App\Library\Application\Message\FilesDiscovered;
use App\Library\Application\Port\LibraryMediaFilesInterface;
use App\Shared\Domain\Model\Uuid;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;

final class GivenUpImportSubscriberTest extends TestCase
{
    /** @var list<array<string, string>> */
    private array $failed = [];

    public function testOnlyAnImportThatDoesNotRunAgainHasFailed(): void
    {
        $import = new FilesDiscovered(new Uuid(), 'music', '/media', [
            new DiscoveredFile('/media/one.flac', 'one.flac', 'flac', 1, 1, 'hash of one'),
            new DiscoveredFile('/media/two.flac', 'two.flac', 'flac', 1, 1, 'hash of two'),
        ]);
        $this->failWith($import, willRetry: true);
        $this->failWith(new \stdClass(), willRetry: false);
        self::assertSame([], $this->failed);

        $this->failWith($import, willRetry: false);
        self::assertSame([['/media/one.flac' => 'hash of one', '/media/two.flac' => 'hash of two']], $this->failed);
    }

    private function failWith(object $message, bool $willRetry): void
    {
        $event = new WorkerMessageFailedEvent(new Envelope($message), 'async', new RuntimeException('The folder /media is empty or cannot be read.'));
        if ($willRetry) {
            $event->setForRetry();
        }
        $files = $this->createStub(LibraryMediaFilesInterface::class);
        $files->method('recordFailedImports')->willReturnCallback(function (Uuid $libraryId, array $hashes): void {
            $this->failed[] = $hashes;
        });

        new GivenUpImportSubscriber($files)->onMessageFailed($event);
    }
}
