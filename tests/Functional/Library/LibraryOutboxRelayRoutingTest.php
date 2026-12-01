<?php

declare(strict_types=1);

namespace App\Tests\Functional\Library;

use App\Library\Application\DTO\DiscCandidateKind;
use App\Library\Application\Message\DiscBackupObserved;
use App\Library\Application\Message\FilesDiscovered;
use App\Library\Domain\Event\LibraryDirectoryIndexed;
use App\Library\Domain\Event\LibraryDiscBackupObserved;
use App\Shared\Domain\Event\Outbox\OutboxEventDispatcherInterface;
use App\Shared\Domain\Model\Uuid;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

final class LibraryOutboxRelayRoutingTest extends KernelTestCase
{
    public function testTheRelayHandsDirectoryAndDiscObservationsToCatalogOverAsync(): void
    {
        self::bootKernel();
        $relay = self::getContainer()->get(OutboxEventDispatcherInterface::class);
        self::assertInstanceOf(OutboxEventDispatcherInterface::class, $relay);
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        $library = '0199fba0-7c00-7000-8000-000000000001';
        $backup = '0199fba0-7c00-7000-8000-000000000002';
        $metadata = ['format' => 'dvd', 'titles' => [
            ['key' => 'dvd:title:1', 'number' => 1, 'duration' => 60.0, 'chapters' => [['number' => 1, 'start' => 0.0, 'end' => 60.0]]],
        ]];

        $relay->dispatch(new LibraryDiscBackupObserved($backup, $library, 'Heat (1995)/VIDEO_TS', 'dvd_folder', true, $metadata), 41);
        $relay->dispatch(new LibraryDirectoryIndexed($library, 'movie', '/media/movies/Heat (1995)', []), 42);

        $messages = array_map(static fn (Envelope $envelope): object => $envelope->getMessage(), $transport->getSent());
        self::assertEquals([
            new DiscBackupObserved(Uuid::fromString($backup), Uuid::fromString($library), 'Heat (1995)/VIDEO_TS', DiscCandidateKind::DvdFolder, true, $metadata),
            new FilesDiscovered(Uuid::fromString($library), 'movie', '/media/movies/Heat (1995)', []),
        ], $messages);
    }
}
