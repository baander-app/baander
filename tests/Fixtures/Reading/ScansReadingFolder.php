<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Reading;

use App\Library\Application\Message\FilesDiscovered;
use App\Library\Domain\Model\Library;
use App\Library\Domain\Repository\LibraryRepositoryInterface;
use App\Library\Domain\ValueObject\LibraryPath;
use App\Library\Domain\ValueObject\LibrarySlug;
use App\Library\Domain\ValueObject\LibraryType;
use App\Shared\Domain\Event\Outbox\RelayOutboxCommand;
use App\Shared\Domain\Event\Outbox\RelayOutboxHandler;
use App\Shared\Domain\ValueObject\FilesystemType;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/** A library of publications with a folder on disk, for tests that import what a scan of it publishes. */
trait ScansReadingFolder
{
    private string $root;
    private Library $library;

    protected function setUp(): void
    {
        self::bootKernel();
        $suffix = random_bytes(4) |> bin2hex(...);
        $this->root = sys_get_temp_dir() . '/baander-publications-' . $suffix;
        new Filesystem()->mkdir($this->root);
        $this->library = Library::create('Magazines', new LibrarySlug('magazines-' . $suffix), new LibraryPath($this->root), LibraryType::Publication, FilesystemType::Local);
        self::getContainer()->get(LibraryRepositoryInterface::class)->save($this->library);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->root);
        parent::tearDown();
    }

    private function file(string $name, string $contents): void
    {
        new Filesystem()->dumpFile($this->root . '/' . $name, $contents);
        new Filesystem()->mkdir($this->root . '/2026');
    }

    /** @return list<FilesDiscovered> */
    private function scan(bool $rescan = false): array
    {
        $async = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $async);
        $async->reset();
        $tester = new CommandTester(new Application(self::$kernel)->find('app:library:scan'));
        self::assertSame(0, $tester->execute(['library' => $this->library->getSlug()->toString()] + ($rescan ? ['--rescan' => true] : [])), $tester->getDisplay());
        self::getContainer()->get(RelayOutboxHandler::class)(new RelayOutboxCommand());

        return array_filter(
            array_map(static fn (Envelope $envelope): object => $envelope->getMessage(), $async->getSent()),
            static fn (object $message): bool => $message instanceof FilesDiscovered,
        ) |> array_values(...);
    }

    /** @return list<mixed> */
    private function column(string $sql): array
    {
        return $this->connection()->fetchFirstColumn($sql);
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
