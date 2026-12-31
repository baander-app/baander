<?php

declare(strict_types=1);

namespace App\Tests\Fixtures\Books;

use App\Books\Application\Service\BookCoverStore;
use App\Books\Application\Service\BookFileReader;
use App\Books\Application\Service\BookFiling;
use App\Books\Application\Service\BookIngest;
use App\Books\Domain\Repository\BookRepositoryInterface;
use App\Library\Application\Message\FilesDiscovered;
use App\Library\Application\Port\LibraryMediaFilesInterface;
use App\Library\Domain\Model\Library;
use App\Library\Domain\Repository\LibraryRepositoryInterface;
use App\Library\Domain\ValueObject\LibraryPath;
use App\Library\Domain\ValueObject\LibrarySlug;
use App\Library\Domain\ValueObject\LibraryType;
use App\Shared\Application\Port\TransactionPortInterface;
use App\Shared\Domain\Event\Outbox\RelayOutboxCommand;
use App\Shared\Domain\Event\Outbox\RelayOutboxHandler;
use App\Shared\Domain\ValueObject\FilesystemType;
use Doctrine\DBAL\Connection;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/** A library of books with a folder on disk, for tests that import what a scan of it publishes. */
trait ScansBookFolder
{
    /** Long enough to tell a book by. */
    private const string TALE = 'Den første aften kom færgen sent. Fyret blinkede to gange, og så var der stille på øen. ';

    private string $root;
    private Library $library;
    private ScriptedBooks $reader;
    private string $scanOutput = '';

    private function makeLibrary(): void
    {
        $suffix = random_bytes(4) |> bin2hex(...);
        $this->root = sys_get_temp_dir() . '/baander-books-' . $suffix;
        new Filesystem()->mkdir($this->root);
        $this->library = Library::create('Books', new LibrarySlug('books-' . $suffix), new LibraryPath($this->root), LibraryType::Book, FilesystemType::Local);
        static::getContainer()->get(LibraryRepositoryInterface::class)->save($this->library);
        $this->reader = new ScriptedBooks();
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

    private function rename(string $from, string $to): void
    {
        new Filesystem()->mkdir(dirname($this->root . '/' . $to));
        new Filesystem()->rename($this->root . '/' . $from, $this->root . '/' . $to);
    }

    /** @return string of about 20 pages, which belongs to the name alone */
    private static function tale(string $name): string
    {
        $text = '';
        for ($page = 1; $page <= 30; ++$page) {
            $text .= "{$name} {$page}. " . self::TALE;
        }

        return trim($text);
    }

    /** @return list<FilesDiscovered> */
    private function scan(bool $rescan = false): array
    {
        $async = static::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $async);
        $async->reset();
        $tester = $this->runScan($rescan);
        self::assertSame(0, $tester->getStatusCode(), $tester->getDisplay());
        $this->scanOutput = (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
        static::getContainer()->get(RelayOutboxHandler::class)(new RelayOutboxCommand());

        return array_filter(
            array_map(static fn (Envelope $envelope): object => $envelope->getMessage(), $async->getSent()),
            static fn (object $message): bool => $message instanceof FilesDiscovered,
        ) |> array_values(...);
    }

    private function runScan(bool $rescan = false): CommandTester
    {
        $tester = new CommandTester(new Application(static::$kernel)->find('app:library:scan'));
        $tester->execute(['library' => $this->library->getSlug()->toString()] + ($rescan ? ['--rescan' => true] : []));

        return $tester;
    }

    private function scanAndImport(bool $rescan = false): void
    {
        foreach ($this->scan($rescan) as $message) {
            $import = $this->ingest()->import($this->library->getId(), 'book', $message->files);
            self::assertSame([], $import->failures);
            static::getContainer()->get(LibraryMediaFilesInterface::class)->recordImports($this->library->getId(), array_column($message->files, 'hash', 'absolutePath'));
        }
    }

    private function ingest(): BookIngest
    {
        $container = static::getContainer();

        return new BookIngest(
            $container->get(BookRepositoryInterface::class),
            new BookFileReader($this->reader),
            $container->get(BookCoverStore::class),
            $container->get(BookFiling::class),
            $container->get(LibraryMediaFilesInterface::class),
            $container->get(TransactionPortInterface::class),
            new NullLogger(),
        );
    }

    /** @return list<mixed> */
    private function column(string $sql): array
    {
        return $this->connection()->fetchFirstColumn($sql);
    }

    private function connection(): Connection
    {
        return static::getContainer()->get(Connection::class);
    }
}
